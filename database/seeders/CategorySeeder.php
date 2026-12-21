<?php

namespace Database\Seeders;

use App\Domain\Catalog\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->tree() as $mainSortOrder => $main) {
            $parent = $this->seedCategory($main, null, $mainSortOrder + 1);

            foreach ($main['children'] as $childSortOrder => $child) {
                $this->seedCategory($child, $parent->id, $childSortOrder + 1);
            }
        }
    }

    /**
     * @param  array{slug: string, name: string, name_ar: string}  $category
     */
    private function seedCategory(array $category, ?int $parentId, int $sortOrder): Category
    {
        return Category::query()->firstOrCreate(
            ['slug' => $category['slug']],
            [
                'parent_id' => $parentId,
                'name' => $category['name'],
                'name_ar' => $category['name_ar'],
                'sort_order' => $sortOrder,
                'is_active' => true,
            ],
        );
    }

    /**
     * @return list<array{slug: string, name: string, name_ar: string, children: list<array{slug: string, name: string, name_ar: string}>}>
     */
    private function tree(): array
    {
        return [
            [
                'slug' => 'clothing',
                'name' => 'Clothing',
                'name_ar' => 'ملابس',
                'children' => [
                    ['slug' => 'knitwear', 'name' => 'Knitwear', 'name_ar' => 'ملابس صوفية'],
                    ['slug' => 'hats-and-scarves', 'name' => 'Hats and scarves', 'name_ar' => 'قبعات وأوشحة'],
                    ['slug' => 'socks-and-gloves', 'name' => 'Socks and gloves', 'name_ar' => 'جوارب وقفازات'],
                ],
            ],
            [
                'slug' => 'food-and-drink',
                'name' => 'Food and drink',
                'name_ar' => 'مأكولات ومشروبات',
                'children' => [
                    ['slug' => 'tea', 'name' => 'Tea', 'name_ar' => 'شاي'],
                    ['slug' => 'teaware', 'name' => 'Teaware', 'name_ar' => 'أدوات الشاي'],
                ],
            ],
            [
                'slug' => 'home-and-kitchen',
                'name' => 'Home and kitchen',
                'name_ar' => 'المنزل والمطبخ',
                'children' => [
                    ['slug' => 'mugs-and-cups', 'name' => 'Mugs and cups', 'name_ar' => 'أكواب وفناجين'],
                    ['slug' => 'bowls-and-plates', 'name' => 'Bowls and plates', 'name_ar' => 'أوعية وأطباق'],
                    ['slug' => 'home-decor', 'name' => 'Home decor', 'name_ar' => 'ديكور المنزل'],
                ],
            ],
            [
                'slug' => 'stationery',
                'name' => 'Stationery',
                'name_ar' => 'قرطاسية',
                'children' => [
                    ['slug' => 'notebooks', 'name' => 'Notebooks', 'name_ar' => 'دفاتر'],
                    ['slug' => 'pens-and-pencils', 'name' => 'Pens and pencils', 'name_ar' => 'أقلام'],
                    ['slug' => 'desk', 'name' => 'Desk', 'name_ar' => 'لوازم المكتب'],
                ],
            ],
            [
                'slug' => 'electronics',
                'name' => 'Electronics',
                'name_ar' => 'إلكترونيات',
                'children' => [
                    ['slug' => 'cables-and-chargers', 'name' => 'Cables and chargers', 'name_ar' => 'كابلات وشواحن'],
                    ['slug' => 'desk-tech', 'name' => 'Desk tech', 'name_ar' => 'تقنيات المكتب'],
                    ['slug' => 'audio', 'name' => 'Audio', 'name_ar' => 'صوتيات'],
                ],
            ],
            [
                'slug' => 'garden',
                'name' => 'Garden',
                'name_ar' => 'الحديقة',
                'children' => [
                    ['slug' => 'houseplants', 'name' => 'Houseplants', 'name_ar' => 'نباتات منزلية'],
                    ['slug' => 'garden-tools', 'name' => 'Garden tools', 'name_ar' => 'أدوات الحديقة'],
                ],
            ],
        ];
    }
}
