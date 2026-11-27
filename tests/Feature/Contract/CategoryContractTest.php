<?php

namespace Tests\Feature\Contract;

use App\Models\Category;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

class CategoryContractTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    private const BASE_KEYS = [
        'id', 'name', 'slug', 'parent_id', 'media_id', 'created_at', 'updated_at',
    ];

    public function test_index_is_a_paginated_envelope_with_parent_and_media(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        Category::create(['name' => 'Điện thoại', 'slug' => 'dien-thoai']);

        $response = $this->getJson($this->adminUrl('admin/categories'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        // index eager-load parent + media (không load children).
        $this->assertJsonListKeys($response, [...self::BASE_KEYS, 'media', 'parent']);
        $response->assertJsonPath('meta.total', 1);
    }

    public function test_tree_returns_a_plain_list_with_nested_children(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        $root = Category::create(['name' => 'Gốc', 'slug' => 'goc']);
        Category::create(['name' => 'Con', 'slug' => 'con', 'parent_id' => $root->id]);

        // Tree dùng chung endpoint với index, chỉ khác query param.
        $response = $this->getJson($this->tenantUrl($domain, 'categories?tree=1'))->assertOk();

        $this->assertEnvelope($response);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.slug', 'goc');
        $response->assertJsonCount(1, 'data.0.children');
        $response->assertJsonPath('data.0.children.0.slug', 'con');
    }

    public function test_public_index_is_paginated_too(): void
    {
        [, , $domain] = $this->actingAsTenantRole('owner');
        Category::create(['name' => 'Phụ kiện', 'slug' => 'phu-kien']);

        $response = $this->getJson($this->tenantUrl($domain, 'categories'))->assertOk();

        $this->assertEnvelope($response, ['current_page', 'last_page', 'per_page', 'total']);
        $response->assertJsonPath('data.0.slug', 'phu-kien');
    }

    public function test_store_returns_the_category_in_data(): void
    {
        $this->actingAsTenantRole('owner');

        $response = $this->postJson($this->adminUrl('admin/categories'), [
            'name' => 'Điện thoại',
        ])->assertCreated();

        $response->assertJsonPath('message', 'Tạo danh mục thành công');
        // store chỉ load parent + media.
        $this->assertJsonKeys($response, [...self::BASE_KEYS, 'media', 'parent']);
        $response->assertJsonPath('data.slug', 'dien-thoai');
    }

    public function test_show_returns_the_category_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $category = Category::create(['name' => 'Máy tính', 'slug' => 'may-tinh']);

        $response = $this->getJson($this->adminUrl('admin/categories/'.$category->id))->assertOk();

        $response->assertJsonPath('data.slug', 'may-tinh');
        // show load thêm products nên payload không có key đó (Resource không khai báo).
        $this->assertArrayHasKey('children', $response->json('data'));
    }

    public function test_update_returns_the_category_in_data(): void
    {
        $this->actingAsTenantRole('owner');
        $category = Category::create(['name' => 'Cũ', 'slug' => 'cu']);

        $response = $this->putJson($this->adminUrl('admin/categories/'.$category->id), [
            'name' => 'Mới',
        ])->assertOk();

        $response->assertJsonPath('message', 'Cập nhật danh mục thành công');
        $response->assertJsonPath('data.name', 'Mới');
        $response->assertJsonPath('data.slug', 'moi');
    }

    public function test_a_category_cannot_become_its_own_parent(): void
    {
        $this->actingAsTenantRole('owner');
        $category = Category::create(['name' => 'Tự thân', 'slug' => 'tu-than']);

        $this->putJson($this->adminUrl('admin/categories/'.$category->id), [
            'parent_id' => $category->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['parent_id']);
    }

    public function test_destroy_reparents_children_and_keeps_the_message_body(): void
    {
        $this->actingAsTenantRole('owner');
        // 3 cấp: grand -> root -> child. Xoá `root` phải đưa `child` lên `grand`,
        // không chỉ để mồ côi (null) — nếu chỉ có 2 cấp thì phép so sánh
        // parent_id chỉ là assertNull và không chứng minh được reparent.
        $grand = Category::create(['name' => 'Ông', 'slug' => 'ong-'.uniqid()]);
        $root = Category::create(['name' => 'Cha', 'slug' => 'cha-'.uniqid(), 'parent_id' => $grand->id]);
        $child = Category::create(['name' => 'Con', 'slug' => 'con-'.uniqid(), 'parent_id' => $root->id]);

        $this->deleteJson($this->adminUrl('admin/categories/'.$root->id))
            ->assertOk()
            ->assertExactJson(['message' => 'Xóa danh mục thành công']);

        $this->assertSame($grand->id, $child->fresh()->parent_id);
    }
}
