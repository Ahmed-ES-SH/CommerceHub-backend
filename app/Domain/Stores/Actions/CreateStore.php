<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\StorePages\Support\DefaultPage;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Exceptions\StoreAlreadyExists;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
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
     * @param  string  $locale  the seller's language, in which the default landing page is written
     *
     * @throws StoreAlreadyExists also when a concurrent request wins the owner_id unique
     * @throws ValidationException when the address was taken after it was validated
     */
    public function handle(User $owner, string $name, string $slug, string $description, ?array $theme = null, string $locale = 'en'): Store
    {
        try {
            $store = DB::transaction(function () use ($owner, $name, $slug, $description, $theme, $locale): Store {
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

                $sections = DefaultPage::sections($store->name, $description, $locale);

                StorePage::query()->create([
                    'store_id' => $store->id,
                    'draft_sections' => $sections,
                    'published_sections' => $sections,
                    'schema_version' => 1,
                    'published_at' => now(),
                    'draft_saved_at' => now(),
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
}
