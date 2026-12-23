<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Support\CatalogLimits;
use App\Domain\Catalog\Support\OptionNames;
use App\Domain\Catalog\Support\OptionsSignature;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Renames option names on every variant of a product, archived ones too, all or nothing
 * (US-CAT-01, contracts/vendor.md §Renaming a product's option names). One variant at a time can't
 * do it: each change is checked against the names the other variants still carry.
 *
 * A rename must never make a checkout fail. `options_signature` is part of a unique index, so
 * changing it needs `FOR UPDATE` on the variant, which conflicts with the `KEY SHARE` lock an order
 * line takes on its variant, in cart order. The variants are therefore locked with `NOWAIT`: a
 * transaction that never waits for them can't be part of a deadlock. It gives up and starts again.
 */
class RenameProductOptions
{
    private const int LOCK_ATTEMPTS = 3;

    private const int LOCK_RETRY_MILLISECONDS = 100;

    private const string LOCK_NOT_AVAILABLE = '55P03';

    /**
     * @param  list<array{from: string, to: string}>  $renames  no `from` and no `to` listed twice
     *
     * @throws ValidationException when the product has no `from`, or a `to` doesn't fit beside its names
     * @throws ApiException PRODUCT_BUSY
     */
    public function handle(Product $product, Store $store, array $renames): Product
    {
        try {
            $renamedProduct = retry(
                self::LOCK_ATTEMPTS,
                fn (): Product => DB::transaction(fn (): Product => $this->renameLocked($product, $store, $renames)),
                self::LOCK_RETRY_MILLISECONDS,
                $this->isLockNotAvailable(...),
            );
        } catch (QueryException $exception) {
            throw $this->isLockNotAvailable($exception)
                ? new ApiException(ErrorCode::ProductBusy, 'The product is being changed elsewhere. Try again in a moment.', previous: $exception)
                : $exception;
        }

        return $renamedProduct->load(['variants', 'images']);
    }

    private function isLockNotAvailable(Throwable $exception): bool
    {
        return $exception instanceof QueryException && $exception->getCode() === self::LOCK_NOT_AVAILABLE;
    }

    /**
     * @param  list<array{from: string, to: string}>  $renames
     */
    private function renameLocked(Product $product, Store $store, array $renames): Product
    {
        $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
        $variants = $this->lockVariants($lockedProduct);
        $this->guardNames($variants, $renames);
        $this->saveRenamed($this->fillRenamed($variants, $renames));
        DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));

        return $lockedProduct;
    }

    /**
     * @return Collection<int, ProductVariant> by id
     *
     * @throws QueryException when another transaction holds one of them
     */
    private function lockVariants(Product $product): Collection
    {
        return ProductVariant::query()
            ->where('product_id', $product->id)
            ->orderBy('id')
            ->lock('for update nowait')
            ->get();
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants  every variant of the product
     * @param  list<array{from: string, to: string}>  $renames
     *
     * @throws ValidationException
     */
    private function guardNames(Collection $variants, array $renames): void
    {
        $names = OptionNames::across($variants->map(fn (ProductVariant $variant): array => $variant->attributes ?? [])->all());
        $keptNames = array_diff($names, array_map(fn (array $rename): string => OptionNames::normalize($rename['from']), $renames));
        $errors = [];

        foreach ($renames as $index => $rename) {
            if (! in_array(OptionNames::normalize($rename['from']), $names, true)) {
                $errors["renames.{$index}.from"] = 'The product has no option with this name.';
            }
            if (in_array(OptionNames::normalize($rename['to']), $keptNames, true)) {
                $errors["renames.{$index}.to"] = 'The product already has an option with this name.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants
     * @param  list<array{from: string, to: string}>  $renames
     * @return Collection<int, ProductVariant> the variants that carry a renamed option, not yet saved
     *
     * @throws ValidationException
     */
    private function fillRenamed(Collection $variants, array $renames): Collection
    {
        $newNames = [];
        foreach ($renames as $rename) {
            $newNames[OptionNames::normalize($rename['from'])] = $rename['to'];
        }

        $renamedVariants = new Collection;

        foreach ($variants as $variant) {
            $attributes = $this->renamedAttributes($variant->attributes ?? [], $newNames);

            if ($attributes === $variant->attributes) {
                continue;
            }

            $signature = OptionsSignature::from($attributes);
            $this->guardSignatureLength($signature, $attributes, $renames);
            $renamedVariants->push($variant->fill(['attributes' => $attributes, 'options_signature' => $signature]));
        }

        return $renamedVariants;
    }

    /**
     * @param  array<string, string|int|float>  $attributes  one variant's
     * @param  array<string, string>  $newNames  keyed by the normalised old name
     * @return array<string, string|int|float> the same values, under their new names where they have one
     */
    private function renamedAttributes(array $attributes, array $newNames): array
    {
        $renamed = [];

        foreach ($attributes as $name => $value) {
            $renamed[$newNames[OptionNames::normalize((string) $name)] ?? $name] = $value;
        }

        return $renamed;
    }

    /**
     * @param  array<string, string|int|float>  $attributes  one variant's, renamed
     * @param  list<array{from: string, to: string}>  $renames
     *
     * @throws ValidationException
     */
    private function guardSignatureLength(string $signature, array $attributes, array $renames): void
    {
        if (mb_strlen($signature) <= CatalogLimits::MAX_SIGNATURE_LENGTH) {
            return;
        }

        $index = array_find_key($renames, fn (array $rename): bool => array_key_exists($rename['to'], $attributes));

        throw ValidationException::withMessages([
            "renames.{$index}.to" => 'With this name, the options of a variant would be too long in total.',
        ]);
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants  filled with their new options
     */
    private function saveRenamed(Collection $variants): void
    {
        $this->parkSignatures($variants->filter(fn (ProductVariant $variant): bool => $variant->isDirty('options_signature')));

        foreach ($variants as $variant) {
            $variant->save();
        }
    }

    /**
     * The unique `(product_id, options_signature)` is checked row by row, so in a swap of two names
     * a variant can take the signature another one still has. First each gets a signature no options
     * can produce, as it has no `:`.
     *
     * @param  Collection<int, ProductVariant>  $variants  those whose signature changes
     */
    private function parkSignatures(Collection $variants): void
    {
        ProductVariant::query()
            ->whereKey($variants->modelKeys())
            ->update(['options_signature' => DB::raw("'renaming-' || id")]);
    }
}
