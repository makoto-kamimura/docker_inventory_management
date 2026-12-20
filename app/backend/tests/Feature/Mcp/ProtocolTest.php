<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** HTTP と版の扱い (README の 11.9 節) */
class ProtocolTest extends TestCase
{
    use McpHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcp();
    }

    public function test_get_and_delete_are_not_allowed(): void
    {
        $this->get('/api/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->delete('/api/mcp')->assertStatus(405);
    }

    public function test_disabled_server_is_not_found(): void
    {
        config(['mcp.enabled' => false, 'mcp.oauth_issuer' => 'https://idp.test/auth/v1/']);
        $this->rpc('tools/list', [], $this->mcpToken())->assertNotFound();
        $this->get('/api/mcp')->assertNotFound();
        $this->get('/.well-known/oauth-protected-resource/api/mcp')->assertNotFound();
        $this->getJson('/api/me/mcp', ['Authorization' => 'Bearer '.$this->user->issueApiToken()])->assertExactJson(['enabled' => false]);
    }

    public function test_batch_is_rejected(): void
    {
        $body = json_encode([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']]);
        $this->mcpRaw($body, $this->mcpToken())->assertStatus(400)->assertJsonPath('error.code', -32600);
    }

    public function test_too_large_body_is_rejected(): void
    {
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['pad' => str_repeat('a', 1048576)]]);
        $this->mcpRaw($body, $this->mcpToken())->assertStatus(413);
    }

    public function test_accept_without_json_is_rejected(): void
    {
        $this->rpc('ping', [], $this->mcpToken(), ['Accept' => 'text/html'])->assertStatus(406);
    }

    public function test_parse_error_and_invalid_request(): void
    {
        $token = $this->mcpToken();
        $this->mcpRaw('{not json', $token)->assertStatus(400)->assertJsonPath('error.code', -32700);
        $this->mcpRaw('{"jsonrpc":"1.0","id":1,"method":"ping"}', $token)->assertStatus(400)->assertJsonPath('error.code', -32600);
    }

    public function test_origin_must_be_allowed(): void
    {
        $token = $this->mcpToken();
        $this->rpc('ping', [], $token, ['Origin' => 'https://evil.test'])->assertForbidden();
        $this->rpc('ping', [], $token, ['Origin' => 'https://inventory.test'])->assertOk();
        $this->rpc('ping', [], $token)->assertOk();
    }

    public function test_notification_is_accepted_without_body(): void
    {
        $res = $this->mcpRaw(json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']), $this->mcpToken());
        $res->assertStatus(202);
        $this->assertSame('', $res->getContent());
    }

    public function test_initialize_negotiates_legacy_versions(): void
    {
        $token = $this->mcpToken();
        foreach (['2025-11-25' => '2025-11-25', '2025-06-18' => '2025-06-18', '2024-11-05' => '2025-11-25'] as $sent => $expected) {
            $this->rpc('initialize', ['protocolVersion' => $sent, 'capabilities' => new \stdClass, 'clientInfo' => ['name' => 't', 'version' => '1']], $token)
                ->assertOk()
                ->assertJsonPath('result.protocolVersion', $expected)
                ->assertJsonPath('result.serverInfo.name', 'stockle')
                ->assertJsonPath('result.serverInfo.title', 'ストクル')
                ->assertJsonPath('result.capabilities.tools.listChanged', false);
        }
        $this->assertStringContainsString('list_items', $this->rpc('initialize', ['protocolVersion' => '2025-11-25'], $token)->json('result.instructions'));
    }

    public function test_legacy_requests_with_version_header(): void
    {
        $token = $this->mcpToken();
        $this->rpc('ping', [], $token, ['MCP-Protocol-Version' => '2025-11-25'])->assertOk()->assertExactJson(['jsonrpc' => '2.0', 'id' => 1, 'result' => []]);
        $res = $this->rpc('tools/list', [], $token, ['MCP-Protocol-Version' => '2025-06-18'])->assertOk();
        $this->assertNull($res->json('result.resultType'));
        $this->assertCount(8, $res->json('result.tools'));
    }

    public function test_discover_in_2026_07_28(): void
    {
        $res = $this->rpcModern('server/discover', [], $this->mcpToken())->assertOk();
        $res->assertJsonPath('result.resultType', 'complete')
            ->assertJsonPath('result.supportedVersions', ['2026-07-28', '2025-11-25', '2025-06-18'])
            ->assertJsonPath('result.ttlMs', 3600000)
            ->assertJsonPath('result.cacheScope', 'private');
        $this->assertSame('stockle', $res->json('result._meta')['io.modelcontextprotocol/serverInfo']['name']);
        $this->assertStringContainsString('"tools":{}', $res->getContent());
    }

    public function test_tools_list_in_2026_07_28_is_cacheable_privately(): void
    {
        $this->rpcModern('tools/list', [], $this->mcpToken())->assertOk()
            ->assertJsonPath('result.resultType', 'complete')
            ->assertJsonPath('result.ttlMs', 300000)
            ->assertJsonPath('result.cacheScope', 'private');
    }

    public function test_header_and_meta_mismatch(): void
    {
        $token = $this->mcpToken();
        $params = ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']];
        $this->rpc('tools/list', $params, $token, ['MCP-Protocol-Version' => '2025-11-25'])
            ->assertStatus(400)->assertJsonPath('error.code', -32020);
    }

    public function test_unsupported_version(): void
    {
        $this->rpc('tools/list', [], $this->mcpToken(), ['MCP-Protocol-Version' => '2099-01-01', 'Mcp-Method' => 'tools/list'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', -32022)
            ->assertJsonPath('error.data.requested', '2099-01-01')
            ->assertJsonPath('error.data.supported', ['2026-07-28', '2025-11-25', '2025-06-18']);
    }

    public function test_method_and_name_headers_must_match_body(): void
    {
        $token = $this->mcpToken();
        $this->rpcModern('tools/list', [], $token, ['Mcp-Method' => 'tools/call'])->assertStatus(400)->assertJsonPath('error.code', -32020);
        $this->rpcModern('tools/call', ['name' => 'list_items', 'arguments' => new \stdClass], $token, ['Mcp-Name' => 'get_item'])
            ->assertStatus(400)->assertJsonPath('error.code', -32020);
        $this->rpcModern('tools/call', ['name' => 'list_items', 'arguments' => new \stdClass], $token)
            ->assertOk()->assertJsonPath('result.resultType', 'complete')->assertJsonPath('result.isError', false);
    }

    public function test_unknown_method(): void
    {
        $token = $this->mcpToken();
        $this->rpcModern('resources/list', [], $token)->assertNotFound()->assertJsonPath('error.code', -32601);
        $this->rpc('resources/list', [], $token)->assertOk()->assertJsonPath('error.code', -32601);
        $this->rpcModern('ping', [], $token)->assertNotFound();
    }

    public function test_session_id_is_ignored_and_not_issued(): void
    {
        $res = $this->rpc('ping', [], $this->mcpToken(), ['Mcp-Session-Id' => 'abc'])->assertOk();
        $this->assertFalse($res->headers->has('Mcp-Session-Id'));
    }
}
