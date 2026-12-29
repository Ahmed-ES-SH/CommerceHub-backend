<?php

namespace App\Domain\StorePages\Models;

use App\Domain\Stores\Models\Store;
use Database\Factories\StorePageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A store's landing page (data-model.md §StorePage): ordered `{id, type, props}` sections, edited
 * as a draft and copied to `published_sections` on publish.
 */
#[UseFactory(StorePageFactory::class)]
#[Fillable(['store_id', 'draft_sections', 'published_sections', 'schema_version', 'published_at', 'draft_version', 'draft_saved_at'])]
class StorePage extends Model
{
    /** @use HasFactory<StorePageFactory> */
    use HasFactory;

    /**
     * The column defaults, so that a page without a row reads like a new one.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'draft_sections' => '[]',
        'published_sections' => '[]',
        'schema_version' => 1,
        'draft_version' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'draft_sections' => 'array',
            'published_sections' => 'array',
            'schema_version' => 'integer',
            'published_at' => 'datetime',
            'draft_version' => 'integer',
            'draft_saved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * Whether the sections are the draft. The order of keys in an object doesn't count, because
     * jsonb doesn't keep it; types and the order of lists do.
     *
     * @param  array<mixed>  $sections
     */
    public function draftEquals(array $sections): bool
    {
        return self::sortedByKey($sections) === self::sortedByKey($this->draft_sections);
    }

    /** Whether shoppers already see the draft. */
    public function isDraftPublished(): bool
    {
        return $this->published_at !== null && $this->draftEquals($this->published_sections);
    }

    /**
     * Whether the page was published again after the store opened. A new store's default page is
     * published no later than its row is created, both to the second, and only publishing moves
     * `published_at`.
     */
    public function isPublishedBySeller(): bool
    {
        return $this->published_at !== null && $this->published_at->gt($this->created_at);
    }

    /**
     * @param  array<mixed>  $array
     * @return array<mixed>
     */
    private static function sortedByKey(array $array): array
    {
        ksort($array);

        return array_map(fn (mixed $entry): mixed => is_array($entry) ? self::sortedByKey($entry) : $entry, $array);
    }
}
