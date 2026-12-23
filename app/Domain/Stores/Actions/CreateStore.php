<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Exceptions\StoreAlreadyExists;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Support\StoreLimits;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Opens a user's one store (US-STORE-01): inserts it with the column-default `pending` status and
 * lets ChangeStoreStatus write the null → pending history row in the same transaction
 * (constitution IV). `submitted_at` uses the app clock, like the history row.
 */
class CreateStore
{
    public function __construct(private readonly ChangeStoreStatus $changeStoreStatus) {}

    /**
     * @param  array{primary_color: string, font: string}|null  $theme
     *
     * @throws StoreAlreadyExists also when a concurrent request wins the owner_id unique
     * @throws ValidationException when the address was taken after it was validated
     */
    public function handle(User $owner, string $name, string $slug, string $description, ?array $theme = null): Store
    {
        try {
            $store = DB::transaction(function () use ($owner, $name, $slug, $description, $theme): Store {
                if ($owner->store()->exists()) {
                    throw new StoreAlreadyExists;
                }

                $store = Store::query()->create([
                    'owner_id' => $owner->id,
                    'name' => $name,
                    'slug' => $slug,
                    'description' => $description,
                    'theme' => $theme === null ? [] : (new Store)->themeWith($theme),
                    'submitted_at' => now(),
                ]);

                $this->changeStoreStatus->recordCreation($store, StoreActorType::Vendor, $owner);

                $sections = [
                    [
                        'id' => (string) Str::uuid(),
                        'type' => 'hero',
                        'props' => [
                            'heading' => $store->name,
                            'subheading' => $this->subheading($description),
                        ],
                    ],
                    [
                        'id' => (string) Str::uuid(),
                        'type' => 'product_grid',
                        'props' => ['heading' => 'All products', 'show_filter' => true],
                    ],
                ];

                StorePage::query()->create([
                    'store_id' => $store->id,
                    'draft_sections' => $sections,
                    'published_sections' => $sections,
                    'schema_version' => 1,
                    'published_at' => now(),
                ]);

                return $store->refresh();
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The violated index, not the message: the message also quotes what the user typed.
            throw match ($exception->index) {
                'stores_owner_id_key' => new StoreAlreadyExists($exception),
                'stores_slug_key' => ValidationException::withMessages(['slug' => __('validation.unique', ['attribute' => 'slug'])]),
                default => $exception,
            };
        }

        return $store;
    }

    /**
     * The hero subheading is the store description, cut to the section limit (data-model.md
     * §StorePage). The cut counts characters, not display width: `Str::limit` would measure the
     * width of Arabic text with diacritics and could leave more than the limit behind.
     */
    private function subheading(string $description): string
    {
        if (mb_strlen($description) <= StoreLimits::MAX_HERO_SUBHEADING_LENGTH) {
            return $description;
        }

        $cut = rtrim(mb_substr($description, 0, StoreLimits::MAX_HERO_SUBHEADING_LENGTH - 1));

        return $cut.'…';
    }
}
