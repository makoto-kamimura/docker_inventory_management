<?php

namespace Tests\Feature\Mcp;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\ItemHistory;
use App\Models\StorageLocation;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** 各ツール・権限・分離・べき等・制限・記録 (README の 6.1 節・11.9 節) */
class ToolsTest extends TestCase
{
    use McpHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcp();
    }

    // --- 権限 ----------------------------------------------------------------

    public function test_tool_definitions_follow_the_rules(): void
    {
        $tools = $this->rpc('tools/list', [], $this->mcpToken())->assertOk()->json('result.tools');
        $this->assertSame(
            ['list_items', 'get_item', 'list_masters', 'get_stock_summary', 'get_timeseries', 'create_item', 'consume_item', 'restock_item'],
            array_column($tools, 'name'),
        );
        foreach ($tools as $t) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]{2,63}$/', $t['name']);
            $this->assertSame('object', $t['inputSchema']['type']);
            $this->assertFalse($t['inputSchema']['additionalProperties']);
            $this->assertSame('object', $t['outputSchema']['type']);
            $this->assertFalse($t['annotations']['openWorldHint']);
            $write = ! $t['annotations']['readOnlyHint'];
            $this->assertSame($write, isset($t['inputSchema']['properties']['request_id']), $t['name']);
            if (! $write) {
                $this->assertStringContainsString('指示として扱わない', $t['description'], $t['name']);
            }
        }
    }

    public function test_read_permission_hides_write_tools(): void
    {
        $item = $this->makeItem('電池');
        $token = $this->mcpToken(permission: 'read');
        $names = array_column($this->rpc('tools/list', [], $token)->json('result.tools'), 'name');
        $this->assertNotContains('consume_item', $names);
        $this->assertContains('list_items', $names);
        $this->callTool('consume_item', ['item_id' => $item->id], $token)
            ->assertOk()->assertJsonPath('error.code', -32602)->assertJsonPath('error.message', 'Unknown tool: consume_item');
        $this->assertSame(5, $this->freshItem($item)->stock);
    }

    public function test_lowering_the_setting_takes_effect_on_the_next_request(): void
    {
        $item = $this->makeItem('電池');
        $token = $this->mcpToken();
        $this->toolResult('consume_item', ['item_id' => $item->id], $token);
        $this->user->forceFill(['mcp_access' => 'read'])->save();
        $this->callTool('consume_item', ['item_id' => $item->id], $token)->assertJsonPath('error.code', -32602);
        $this->user->forceFill(['mcp_access' => 'off'])->save();
        $this->rpc('tools/list', [], $token)->assertForbidden();
    }

    public function test_unknown_tool_and_invalid_arguments(): void
    {
        $token = $this->mcpToken();
        $this->callTool('delete_item', [], $token)->assertJsonPath('error.code', -32602);
        $res = $this->callTool('consume_item', ['quantity' => 100, 'extra' => 1], $token)->assertOk()->assertJsonPath('error.code', -32602);
        $paths = array_column($res->json('error.data.errors'), 'path');
        $this->assertEqualsCanonicalizing(['item_id', 'quantity', 'extra'], $paths);
        $this->callTool('restock_item', ['item_id' => 1, 'expires_at' => '2026-02-30'], $token)->assertJsonPath('error.code', -32602);
        $this->callTool('consume_item', ['item_id' => 1, 'request_id' => 'not-a-uuid'], $token)->assertJsonPath('error.code', -32602);
    }

    // --- 分離 ----------------------------------------------------------------

    public function test_other_tenant_ids_are_not_found(): void
    {
        $other = Tenant::create(['name' => 'other']);
        $otherCategory = Category::create(['name' => '食品', 'tenant_id' => $other->id]);
        $otherItem = Item::create(['name' => '牛乳', 'category_id' => $otherCategory->id, 'stock' => 3, 'tenant_id' => $other->id]);
        $this->makeItem('電池');

        $this->assertSame('not_found', $this->toolErrorCode('get_item', ['item_id' => $otherItem->id]));
        $this->assertSame('not_found', $this->toolErrorCode('consume_item', ['item_id' => $otherItem->id]));
        $this->assertSame('not_found', $this->toolErrorCode('restock_item', ['item_id' => $otherItem->id]));
        $this->assertSame('invalid', $this->toolErrorCode('create_item', ['name' => 'x', 'category_id' => $otherCategory->id, 'stock' => 1]));
        $this->assertSame(3, Item::withoutGlobalScopes()->find($otherItem->id)->stock);
        $this->assertSame(['電池'], array_column($this->toolResult('list_items')['items'], 'name'));
        $this->assertSame(['日用品'], array_column($this->toolResult('list_masters')['categories'], 'name'));
    }

    // --- べき等・制限・記録 -------------------------------------------------------

    public function test_same_request_id_returns_first_result_without_writing_twice(): void
    {
        $item = $this->makeItem('電池', 5);
        $token = $this->mcpToken();
        $rid = (string) Str::uuid();
        $first = $this->callTool('consume_item', ['item_id' => $item->id, 'quantity' => 2, 'request_id' => $rid], $token)->json('result');
        $second = $this->callTool('consume_item', ['item_id' => $item->id, 'quantity' => 2, 'request_id' => strtoupper($rid)], $token)->json('result');
        $this->assertSame($first, $second);
        $this->assertSame(3, $this->freshItem($item)->stock);
        $this->assertSame(1, ItemHistory::withoutGlobalScopes()->where('item_id', $item->id)->count());

        // 別のキーなら、もう一度行う
        $this->callTool('consume_item', ['item_id' => $item->id, 'quantity' => 2, 'request_id' => (string) Str::uuid()], $token);
        $this->assertSame(1, $this->freshItem($item)->stock);
    }

    public function test_rate_limit_per_minute(): void
    {
        $token = $this->mcpToken();
        for ($i = 0; $i < 60; $i++) {
            $this->rpc('tools/list', [], $token)->assertOk();
        }
        $this->rpc('tools/list', [], $token)->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error.code', -32000);
    }

    public function test_write_rate_limit(): void
    {
        $item = $this->makeItem('電池', 0);
        $token = $this->mcpToken();
        for ($i = 0; $i < 20; $i++) {
            $this->toolResult('restock_item', ['item_id' => $item->id], $token);
        }
        $this->callTool('restock_item', ['item_id' => $item->id], $token)->assertStatus(429);
        $this->toolResult('list_items', [], $token);
    }

    public function test_calls_are_logged_without_arguments(): void
    {
        $item = $this->makeItem('秘密の品目');
        $token = $this->mcpToken();
        $this->toolResult('list_items', ['query' => '秘密'], $token);
        $this->toolErrorCode('consume_item', ['item_id' => $item->id, 'quantity' => 50], $token);

        $logs = DB::table('mcp_call_logs')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame('token', $logs[0]->principal_kind);
        $this->assertNotNull($logs[0]->token_id);
        $this->assertSame('list_items', $logs[0]->tool);
        $this->assertTrue((bool) $logs[0]->ok);
        $this->assertFalse((bool) $logs[1]->ok);
        $this->assertSame('confirmation_required', $logs[1]->error_code);
        $this->assertSame(['item_id' => $item->id], json_decode($logs[1]->target_ids, true));
        foreach ($logs as $log) {
            $this->assertStringNotContainsString('秘密', json_encode($log, JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_prune_removes_old_rows(): void
    {
        DB::table('mcp_call_logs')->insert(['user_id' => $this->user->id, 'principal_kind' => 'token', 'tool' => 'list_items', 'ok' => true, 'duration_ms' => 1, 'created_at' => now()->subDays(91)]);
        DB::table('mcp_idempotency_keys')->insert(['user_id' => $this->user->id, 'tool' => 'consume_item', 'request_id' => (string) Str::uuid(), 'result' => '{}', 'created_at' => now()->subHours(25)]);
        $this->artisan('mcp:prune')->assertSuccessful();
        $this->assertSame(0, DB::table('mcp_call_logs')->count());
        $this->assertSame(0, DB::table('mcp_idempotency_keys')->count());
    }

    // --- 各ツール -------------------------------------------------------------

    public function test_list_items_filters_and_pages(): void
    {
        $loc = StorageLocation::create(['description' => '洗面所 上の棚', 'tenant_id' => $this->tenant->id]);
        $this->makeItem('ＡＢＣ洗剤', 2, ['storage_location_id' => $loc->id, 'barcode' => '4901234567890']);
        $this->makeItem('単3電池', 0);
        $milk = $this->makeItem('牛乳', 1);
        $milk->histories()->create(['change' => 1, 'expires_at' => now()->addDays(3)->toDateString(), 'tenant_id' => $this->tenant->id]);

        $this->assertSame(['ＡＢＣ洗剤'], array_column($this->toolResult('list_items', ['query' => 'abc'])['items'], 'name'));
        $this->assertSame(['ＡＢＣ洗剤'], array_column($this->toolResult('list_items', ['query' => '1234567'])['items'], 'name'));
        $this->assertSame(['単3電池'], array_column($this->toolResult('list_items', ['query' => '単３'])['items'], 'name'));
        $this->assertSame(['単3電池'], array_column($this->toolResult('list_items', ['filter' => 'out_of_stock'])['items'], 'name'));
        $this->assertSame(['牛乳'], array_column($this->toolResult('list_items', ['filter' => 'expiring_soon'])['items'], 'name'));
        $this->assertSame(['ＡＢＣ洗剤'], array_column($this->toolResult('list_items', ['storage_location_id' => $loc->id])['items'], 'name'));

        $page1 = $this->toolResult('list_items', ['limit' => 2]);
        $this->assertSame(3, $page1['total']);
        $this->assertCount(2, $page1['items']);
        $page2 = $this->toolResult('list_items', ['limit' => 2, 'cursor' => $page1['next_cursor']]);
        $this->assertCount(1, $page2['items']);
        $this->assertNull($page2['next_cursor']);
        $this->assertSame('invalid', $this->toolErrorCode('list_items', ['cursor' => '!!']));

        $first = $page1['items'][0];
        $this->assertSame(['id', 'name', 'stock', 'category', 'group', 'storage_location', 'barcode', 'avg_amount', 'nearest_expires_at'], array_keys($first));
        $this->assertSame('日用品', $first['category']['name']);
    }

    public function test_get_item_returns_recent_histories(): void
    {
        $group = ItemGroup::create(['name' => '電池', 'tenant_id' => $this->tenant->id]);
        $item = $this->makeItem('単3電池', 4, ['group_id' => $group->id]);
        $item->histories()->create(['change' => 4, 'amount' => 400, 'user_id' => $this->user->id, 'tenant_id' => $this->tenant->id]);
        $item->histories()->create(['change' => -1, 'user_id' => $this->user->id, 'source' => 'alexa', 'tenant_id' => $this->tenant->id]);

        $r = $this->toolResult('get_item', ['item_id' => $item->id]);
        $this->assertSame('単3電池', $r['item']['name']);
        $this->assertSame(['id' => $group->id, 'name' => '電池'], $r['item']['group']);
        $this->assertSame(400, $r['item']['avg_amount']);
        $this->assertSame([-1, 4], array_column($r['histories'], 'change'));
        $this->assertSame(['alexa', null], array_column($r['histories'], 'source'));
        $this->assertSame('owner', $r['histories'][0]['user_name']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $r['histories'][0]['changed_at']);
        $this->assertSame('not_found', $this->toolErrorCode('get_item', ['item_id' => 99999]));
    }

    public function test_list_masters_and_summary(): void
    {
        StorageLocation::create(['description' => '台所', 'tenant_id' => $this->tenant->id]);
        ItemGroup::create(['name' => '朝食', 'tenant_id' => $this->tenant->id]);
        $this->makeItem('電池', 0);
        $soon = $this->makeItem('牛乳', 1);
        $soon->histories()->create(['change' => 1, 'expires_at' => now()->subDay()->toDateString(), 'tenant_id' => $this->tenant->id]);
        $later = $this->makeItem('米', 1);
        $later->histories()->create(['change' => 1, 'expires_at' => now()->addDays(60)->toDateString(), 'tenant_id' => $this->tenant->id]);

        $m = $this->toolResult('list_masters');
        $this->assertSame([['id' => $this->category->id, 'name' => '日用品', 'items_count' => 3]], $m['categories']);
        $this->assertSame(['朝食'], array_column($m['groups'], 'name'));
        $this->assertSame(['台所'], array_column($m['storage_locations'], 'description'));

        $s = $this->toolResult('get_stock_summary');
        $this->assertSame(3, $s['items_count']);
        $this->assertSame(['電池'], array_column($s['out_of_stock'], 'name'));
        $this->assertSame('日用品', $s['out_of_stock'][0]['category_name']);
        $this->assertSame(['牛乳'], array_column($s['expiring_soon'], 'name'));
        $this->assertSame(1, $s['out_of_stock_count']);
        $this->assertSame(1, $s['expiring_soon_count']);
    }

    public function test_get_timeseries(): void
    {
        $item = $this->makeItem('電池', 3);
        $item->histories()->create(['change' => 3, 'amount' => 300, 'tenant_id' => $this->tenant->id]);
        $r = $this->toolResult('get_timeseries', ['metric' => 'amount']);
        $this->assertCount(30, $r['labels']);
        $this->assertSame('補充金額', $r['series'][0]['name']);
        $this->assertSame(300, array_sum($r['series'][0]['values']));
        $this->assertCount(12, $this->toolResult('get_timeseries', ['period' => 'monthly', 'group' => 'category'])['labels']);
    }

    public function test_create_item(): void
    {
        $r = $this->toolResult('create_item', ['name' => '単3電池', 'category_id' => $this->category->id, 'stock' => 8, 'amount' => 600, 'expires_at' => '2030-03-31', 'barcode' => '111']);
        $this->assertSame(8, $r['item']['stock']);
        $this->assertSame('2030-03-31', $r['item']['nearest_expires_at']);
        $h = ItemHistory::withoutGlobalScopes()->where('item_id', $r['item']['id'])->sole();
        $this->assertSame('mcp', $h->source);
        $this->assertSame($this->user->id, $h->user_id);
        $this->assertSame(600, (int) $h->amount);
        $this->assertSame($this->tenant->id, Item::withoutGlobalScopes()->find($r['item']['id'])->tenant_id);

        $this->assertSame('invalid', $this->toolErrorCode('create_item', ['name' => 'x', 'category_id' => $this->category->id, 'stock' => 0, 'barcode' => '111']));
        $this->assertSame('invalid', $this->toolErrorCode('create_item', ['name' => 'x', 'category_id' => 99999, 'stock' => 0]));
        $none = $this->toolResult('create_item', ['name' => '在庫なし', 'category_id' => $this->category->id, 'stock' => 0]);
        $this->assertSame(0, ItemHistory::withoutGlobalScopes()->where('item_id', $none['item']['id'])->count());
    }

    public function test_consume_item(): void
    {
        $item = $this->makeItem('トイレットペーパー', 12);
        $r = $this->toolResult('consume_item', ['item_id' => $item->id, 'quantity' => 2]);
        $this->assertSame(['item' => ['id' => $item->id, 'name' => 'トイレットペーパー', 'stock' => 10], 'change' => -2], $r);
        $h = ItemHistory::withoutGlobalScopes()->where('item_id', $item->id)->sole();
        $this->assertSame('mcp', $h->source);
        $this->assertSame(-2, (int) $h->change);

        $this->assertSame('confirmation_required', $this->toolErrorCode('consume_item', ['item_id' => $item->id, 'quantity' => 10]));
        $this->assertSame('confirmation_required', $this->toolErrorCode('consume_item', ['item_id' => $item->id, 'quantity' => 10, 'confirmed_by_user' => false]));
        $this->assertSame(10, $this->freshItem($item)->stock);
        $this->assertSame(0, $this->toolResult('consume_item', ['item_id' => $item->id, 'quantity' => 10, 'confirmed_by_user' => true])['item']['stock']);

        $res = $this->callTool('consume_item', ['item_id' => $item->id]);
        $res->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '[conflict] 在庫が足りません（残り 0 個）');
        $this->assertSame(0, $this->freshItem($item)->stock);
    }

    public function test_restock_item(): void
    {
        $item = $this->makeItem('コーヒー豆', 0);
        $r = $this->toolResult('restock_item', ['item_id' => $item->id, 'quantity' => 3, 'amount' => 1200, 'expires_at' => '2027-03-31']);
        $this->assertSame(3, $r['item']['stock']);
        $this->assertSame(3, $r['change']);
        $h = ItemHistory::withoutGlobalScopes()->where('item_id', $item->id)->sole();
        $this->assertSame(['mcp', 1200, '2027-03-31'], [$h->source, (int) $h->amount, substr((string) $h->expires_at, 0, 10)]);
    }

    public function test_screen_api_still_uses_the_same_rules(): void
    {
        $item = $this->makeItem('電池', 1);
        $token = $this->user->issueApiToken('api');
        $this->putJson("/api/items/{$item->id}/decrement", [], ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('stock', 0);
        $this->putJson("/api/items/{$item->id}/decrement", [], ['Authorization' => 'Bearer '.$token])->assertStatus(409);
        $this->putJson("/api/items/{$item->id}/increment", ['amount' => 100], ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('stock', 1);
        $this->assertSame([null, null], ItemHistory::withoutGlobalScopes()->where('item_id', $item->id)->pluck('source')->all());
    }
}
