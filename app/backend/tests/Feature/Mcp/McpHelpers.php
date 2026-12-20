<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiToken;
use App\Models\Category;
use App\Models\Item;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/** MCP のテストの共通の準備 (README の 6.1 節・11.9 節) */
trait McpHelpers
{
    protected Tenant $tenant;

    protected User $user;

    protected Category $category;

    protected function setUpMcp(): void
    {
        config([
            'mcp.enabled' => true,
            'mcp.resource_url' => 'https://inventory.test/api/mcp',
            'mcp.oauth_issuer' => '',
            'mcp.allowed_origins' => ['https://inventory.test'],
        ]);
        $this->tenant = Tenant::create(['name' => 'family']);
        $this->user = $this->makeUser($this->tenant, 'read_write');
        $this->category = Category::create(['name' => '日用品', 'tenant_id' => $this->tenant->id]);
    }

    protected function makeUser(Tenant $tenant, string $access = 'read_write', string $name = 'owner'): User
    {
        $user = User::create(['name' => $name, 'email' => $name.'-'.$tenant->id.'@test.local', 'password' => 'password-123', 'tenant_id' => $tenant->id]);
        $user->forceFill(['mcp_access' => $access])->save();

        return $user;
    }

    /** AI 連携トークンを作る (平文を返す) */
    protected function mcpToken(?User $user = null, string $permission = 'read_write', ?\DateTimeInterface $expiresAt = null): string
    {
        $user ??= $this->user;
        $plain = ApiToken::MCP_PREFIX.bin2hex(random_bytes(16));
        $user->apiTokens()->create([
            'name' => 'test',
            'token' => ApiToken::hash($plain),
            'login_method' => ApiToken::MCP,
            'abilities' => ApiToken::MCP_ABILITIES[$permission],
            'expires_at' => $expiresAt ?? now()->addDays(30),
        ]);

        return $plain;
    }

    protected function makeItem(string $name, int $stock = 5, array $extra = []): Item
    {
        return Item::create(['name' => $name, 'category_id' => $this->category->id, 'stock' => $stock, 'tenant_id' => $this->tenant->id] + $extra);
    }

    /** /api/mcp に生の本文を送る */
    protected function mcpRaw(string $body, ?string $token, array $headers = []): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        foreach ($headers as $k => $v) {
            $key = strtoupper(str_replace('-', '_', $k));
            if ($v === null) {
                unset($server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key]);
            } else {
                $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_'.$key] = $v;
            }
        }

        return $this->call('POST', '/api/mcp', [], [], [], $server, $body);
    }

    protected function rpc(string $method, array $params = [], ?string $token = null, array $headers = [], mixed $id = 1): TestResponse
    {
        $msg = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
        if ($params !== []) {
            $msg['params'] = $params;
        }

        return $this->mcpRaw(json_encode($msg), $token, $headers);
    }

    /** 2026-07-28 の要求 (ヘッダーと _meta をそろえる) */
    protected function rpcModern(string $method, array $params, string $token, array $headers = []): TestResponse
    {
        $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass];
        $h = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method];
        if ($method === 'tools/call') {
            $h['Mcp-Name'] = $params['name'];
        }

        return $this->rpc($method, $params, $token, $headers + $h);
    }

    protected function callTool(string $name, array $args = [], ?string $token = null): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $args], $token ?? $this->mcpToken());
    }

    /** 成功したツールの structuredContent */
    protected function toolResult(string $name, array $args = [], ?string $token = null): array
    {
        $res = $this->callTool($name, $args, $token)->assertOk();
        $this->assertFalse($res->json('result.isError'), json_encode($res->json(), JSON_UNESCAPED_UNICODE));

        return $res->json('result.structuredContent');
    }

    /** 業務上のエラーの code */
    protected function toolErrorCode(string $name, array $args = [], ?string $token = null): string
    {
        $res = $this->callTool($name, $args, $token)->assertOk();
        $this->assertTrue($res->json('result.isError'), json_encode($res->json(), JSON_UNESCAPED_UNICODE));

        $this->assertArrayNotHasKey('structuredContent', $res->json('result'));
        $this->assertMatchesRegularExpression('/^\[([a-z_]+)\] ./u', $res->json('result.content.0.text'));
        preg_match('/^\[([a-z_]+)\]/', $res->json('result.content.0.text'), $m);

        return $m[1];
    }

    protected function freshItem(Item $item): Item
    {
        return Item::withoutGlobalScopes()->findOrFail($item->id);
    }
}
