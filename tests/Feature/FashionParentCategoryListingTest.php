<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TenantApiTestCase;

class FashionParentCategoryListingTest extends TenantApiTestCase
{
    public function test_fashion_demo_parent_slug_aggregates_children_and_leaf_stays_exact(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $tenant->fashion_profile = 'nep-studio';
        $tenant->demo = true;
        $tenant->save();

        [$parent, $children, $parentCount, $leafCount] = $this->seedCategoryTree();

        $parentResponse = $this->getJson($this->tenantUrl($domain, 'products?category_slug='.$parent->slug.'&per_page=50'))
            ->assertOk()
            ->assertJsonPath('meta.total', $parentCount);

        $this->assertCount(15, $parentResponse->json('data'));

        $this->getJson($this->tenantUrl($domain, 'products?category_slug='.$parent->slug.'&per_page=10&page=2'))
            ->assertOk()
            ->assertJsonPath('meta.total', $parentCount)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonCount(5, 'data');

        $this->getJson($this->tenantUrl($domain, 'products?category_slug='.$children[0]->slug))
            ->assertOk()
            ->assertJsonPath('meta.total', $leafCount)
            ->assertJsonCount($leafCount, 'data');

        $this->getJson($this->tenantUrl($domain, 'products?category_id='.$parent->id))
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');

        $this->getJson($this->tenantUrl($domain, 'products?category_id='.$children[0]->id))
            ->assertOk()
            ->assertJsonPath('meta.total', $leafCount)
            ->assertJsonCount($leafCount, 'data');
    }

    public function test_ordinary_shop_keeps_exact_parent_slug_filtering(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        [$parent, $children, , $leafCount] = $this->seedCategoryTree();

        $this->getJson($this->tenantUrl($domain, 'products?category_slug='.$parent->slug))
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');

        $this->getJson($this->tenantUrl($domain, 'products?category_slug='.$children[0]->slug))
            ->assertOk()
            ->assertJsonPath('meta.total', $leafCount)
            ->assertJsonCount($leafCount, 'data');
    }

    #[DataProvider('incompleteMarkers')]
    public function test_fashion_aggregation_requires_both_demo_markers(array $markers): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');

        foreach ($markers as $key => $value) {
            $tenant->{$key} = $value;
        }

        $tenant->save();
        [$parent] = $this->seedCategoryTree();

        $this->getJson($this->tenantUrl($domain, 'products?category_slug='.$parent->slug))
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');
    }

    public static function incompleteMarkers(): array
    {
        return [
            'demo without fashion_profile' => [['demo' => true]],
            'fashion_profile without demo' => [['fashion_profile' => 'nep-studio']],
        ];
    }

    public function test_fashion_aggregation_is_disabled_in_production(): void
    {
        [$tenant, , $domain] = $this->actingAsTenantRole('owner');
        $tenant->fashion_profile = 'nep-studio';
        $tenant->demo = true;
        $tenant->save();
        [$parent] = $this->seedCategoryTree();

        $originalEnvironment = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->getJson($this->tenantUrl($domain, 'products?category_slug='.$parent->slug))
                ->assertOk()
                ->assertJsonPath('meta.total', 0)
                ->assertJsonCount(0, 'data');
        } finally {
            $this->app['env'] = $originalEnvironment;
        }
    }

    /**
     * @return array{0: Category, 1: array<int, Category>, 2: int, 3: int}
     */
    private function seedCategoryTree(): array
    {
        $parent = Category::create(['name' => 'Áo thường ngày', 'slug' => 'ao-thuong-ngay']);
        $children = [];

        foreach (['ao-thun-ngan-tay', 'ao-thun-dai-tay', 'ao-polo'] as $slug) {
            $child = Category::create([
                'name' => $slug,
                'slug' => $slug,
                'parent_id' => $parent->id,
            ]);
            $children[] = $child;

            for ($i = 0; $i < 5; $i++) {
                Product::create([
                    'name' => $slug.' '.$i,
                    'slug' => $slug.'-'.$i,
                    'category_id' => $child->id,
                    'base_price' => 199000,
                    'is_active' => true,
                ]);
            }
        }

        return [$parent, $children, 15, 5];
    }
}
