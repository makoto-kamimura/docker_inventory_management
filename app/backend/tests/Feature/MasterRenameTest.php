<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ItemGroup;
use App\Models\StorageLocation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * カテゴリ・グループ・保管場所の名前の変更。
 */
class MasterRenameTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'rename-test']);
        $user = User::create(['name' => 'owner', 'email' => 'owner@test.local', 'password' => 'password-123', 'tenant_id' => $this->tenant->id]);
        $this->token = $user->issueApiToken('api');
    }

    public function test_category_can_be_renamed(): void
    {
        $food = Category::create(['name' => '食品', 'tenant_id' => $this->tenant->id]);
        Category::create(['name' => '日用品', 'tenant_id' => $this->tenant->id]);

        $this->withToken($this->token)->putJson("/api/categories/{$food->id}", ['name' => '食料品'])
            ->assertOk()->assertJsonPath('name', '食料品');
        // 今の名前のままの保存は通す
        $this->withToken($this->token)->putJson("/api/categories/{$food->id}", ['name' => '食料品'])->assertOk();
        // ほかのカテゴリと同じ名前・空は断る
        $this->withToken($this->token)->putJson("/api/categories/{$food->id}", ['name' => '日用品'])
            ->assertStatus(422)->assertJsonValidationErrors('name');
        $this->withToken($this->token)->putJson("/api/categories/{$food->id}", ['name' => ''])->assertStatus(422);

        $this->assertSame('食料品', $food->fresh()->name);
    }

    public function test_category_name_may_match_another_tenant(): void
    {
        $other = Tenant::create(['name' => 'other']);
        Category::create(['name' => '工具', 'tenant_id' => $other->id]);
        $mine = Category::create(['name' => '道具', 'tenant_id' => $this->tenant->id]);

        $this->withToken($this->token)->putJson("/api/categories/{$mine->id}", ['name' => '工具'])->assertOk();
    }

    public function test_item_group_can_be_renamed(): void
    {
        $group = ItemGroup::create(['name' => '洗剤', 'tenant_id' => $this->tenant->id]);
        ItemGroup::create(['name' => '朝食', 'tenant_id' => $this->tenant->id]);

        $this->withToken($this->token)->putJson("/api/item-groups/{$group->id}", ['name' => '食器用洗剤'])
            ->assertOk()->assertJsonPath('name', '食器用洗剤')->assertJsonPath('items_count', 0);
        $this->withToken($this->token)->putJson("/api/item-groups/{$group->id}", ['name' => '朝食'])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        $this->assertSame('食器用洗剤', $group->fresh()->name);
    }

    public function test_storage_location_can_be_renamed(): void
    {
        $location = StorageLocation::create(['description' => '棚A', 'tenant_id' => $this->tenant->id]);

        $this->withToken($this->token)->putJson("/api/storage-locations/{$location->id}", ['description' => "キッチン\n吊り戸棚の左"])
            ->assertOk()->assertJsonPath('description', "キッチン\n吊り戸棚の左");
        $this->withToken($this->token)->putJson("/api/storage-locations/{$location->id}", ['description' => ''])
            ->assertStatus(422);

        $this->assertSame("キッチン\n吊り戸棚の左", $location->fresh()->description);
    }

    public function test_alexa_token_cannot_rename(): void
    {
        $category = Category::create(['name' => '食品', 'tenant_id' => $this->tenant->id]);
        \Illuminate\Support\Facades\Artisan::call('inventory:alexa-token', ['email' => 'owner@test.local']);
        $lines = array_values(array_filter(array_map('trim', explode("\n", \Illuminate\Support\Facades\Artisan::output()))));

        $this->withToken(end($lines))->putJson("/api/categories/{$category->id}", ['name' => '変更'])->assertStatus(403);
        $this->assertSame('食品', $category->fresh()->name);
    }
}
