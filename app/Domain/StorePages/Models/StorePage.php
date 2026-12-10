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
#[Fillable(['store_id', 'draft_sections', 'published_sections', 'schema_version', 'published_at'])]
class StorePage extends Model
{
    /** @use HasFactory<StorePageFactory> */
    use HasFactory;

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
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
