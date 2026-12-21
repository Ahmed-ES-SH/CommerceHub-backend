<?php

use App\Domain\Catalog\Models\Category;
use Database\Seeders\CategorySeeder;

describe('CategorySeeder', function () {
    it('creates 6 main and 16 subcategories', function () {
        $this->seed(CategorySeeder::class);

        expect(Category::query()->whereNull('parent_id')->orderBy('sort_order')->pluck('slug')->all())
            ->toBe(['clothing', 'food-and-drink', 'home-and-kitchen', 'stationery', 'electronics', 'garden'])
            ->and(Category::query()->whereNotNull('parent_id')->count())->toBe(16)
            ->and(Category::query()->where('parent_id', Category::query()->where('slug', 'clothing')->value('id'))
                ->orderBy('sort_order')->pluck('slug')->all())
            ->toBe(['knitwear', 'hats-and-scarves', 'socks-and-gloves']);
    });

    it('adds nothing on a second run and keeps a changed name', function () {
        $this->seed(CategorySeeder::class);
        $clothing = Category::query()->where('slug', 'clothing')->sole();
        $clothing->update(['name' => 'Apparel', 'name_ar' => 'أزياء']);

        $this->seed(CategorySeeder::class);

        expect(Category::query()->count())->toBe(22)
            ->and($clothing->refresh()->name)->toBe('Apparel')
            ->and($clothing->name_ar)->toBe('أزياء');
    });
});
