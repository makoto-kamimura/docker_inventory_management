<?php

namespace Tests\Feature\Mcp;

use App\Models\ApiToken;
use App\Models\Tenant;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 認証と主体の決定 (README の 10 章) */
class AuthTest extends TestCase
{
    use McpHelpers, RefreshDatabase;

    private const ISS = 'https://idp.test/auth/v1/';

    private const RESOURCE = 'https://inventory.test/api/mcp';

    private string $pem;

    private string $evilPem;

    private array $jwk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMcp();
        [$this->pem, $this->jwk] = $this->rsaKey('k1');
        [$this->evilPem] = $this->rsaKey('k1');
        Http::fake(function (HttpRequest $r) {
            if (str_ends_with($r->url(), '/.well-known/openid-configuration')) {
                return Http::response(['issuer' => self::ISS, 'jwks_uri' => 'https://idp.test/auth/v1/oidc/certs']);
            }
            if (str_ends_with($r->url(), '/oidc/certs')) {
                return Http::response(['keys' => [$this->jwk]]);
            }

            return Http::response('', 404);
        });
    }

    private function rsaKey(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $d = openssl_pkey_get_details($key)['rsa'];
        $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

        return [$pem, ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid, 'n' => $b64($d['n']), 'e' => $b64($d['e'])]];
    }

    private function jwt(array $override = [], ?string $pem = null, string $alg = 'RS256'): string
    {
        $claims = array_merge(['iss' => self::ISS, 'aud' => ['claude-client', self::RESOURCE], 'sub' => 'sub-1', 'azp' => 'https://claude.ai/oauth/client.json', 'iat' => time(), 'exp' => time() + 600], $override);

        return JWT::encode(array_filter($claims, fn ($v) => $v !== null), $pem ?? $this->pem, $alg, 'k1');
    }

    private function enableOAuth(): void
    {
        config(['mcp.oauth_issuer' => self::ISS]);
        DB::table('user_identities')->insert(['user_id' => $this->user->id, 'provider' => 'sso', 'subject' => 'sub-1', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_missing_token_is_401_without_error(): void
    {
        $this->rpc('tools/list')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
    }

    public function test_401_points_to_resource_metadata_when_oauth_is_enabled(): void
    {
        $this->enableOAuth();
        $this->rpc('tools/list')->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://inventory.test/.well-known/oauth-protected-resource/api/mcp"');
        $this->rpc('tools/list', [], 'stk_mcp_nope')->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://inventory.test/.well-known/oauth-protected-resource/api/mcp", error="invalid_token"');
    }

    public function test_protected_resource_metadata(): void
    {
        $this->get('/.well-known/oauth-protected-resource')->assertNotFound();
        $this->enableOAuth();
        foreach (['/.well-known/oauth-protected-resource/api/mcp', '/.well-known/oauth-protected-resource'] as $url) {
            $this->get($url)->assertOk()->assertExactJson([
                'resource' => self::RESOURCE,
                'authorization_servers' => [self::ISS],
                'bearer_methods_supported' => ['header'],
                'scopes_supported' => ['openid'],
                'resource_name' => 'ストクル',
            ]);
        }
    }

    public function test_invalid_expired_and_revoked_tokens(): void
    {
        $this->rpc('tools/list', [], 'stk_mcp_wrong')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
        $this->rpc('tools/list', [], $this->mcpToken(expiresAt: now()->subMinute()))->assertUnauthorized();
        $revoked = $this->mcpToken();
        ApiToken::where('login_method', 'mcp')->delete();
        $this->rpc('tools/list', [], $revoked)->assertUnauthorized();
    }

    public function test_login_and_alexa_tokens_cannot_use_mcp(): void
    {
        $this->rpc('tools/list', [], $this->user->issueApiToken('api'))->assertUnauthorized();
        $plain = 'alexa-'.bin2hex(random_bytes(16));
        $this->user->apiTokens()->create(['name' => 'alexa', 'token' => ApiToken::hash($plain), 'login_method' => 'cli', 'abilities' => ApiToken::ALEXA_ABILITIES]);
        $this->rpc('tools/list', [], $plain)->assertUnauthorized();
    }

    public function test_mcp_token_cannot_use_regular_api(): void
    {
        $token = $this->mcpToken();
        $this->getJson('/api/me', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->getJson('/api/items', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->getJson('/api/me/mcp-tokens', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_access_off_is_forbidden(): void
    {
        $this->user->forceFill(['mcp_access' => 'off'])->save();
        $this->rpc('tools/list', [], $this->mcpToken(), [], 7)->assertForbidden()
            ->assertJsonPath('id', 7)
            ->assertJsonPath('error.code', -32001)
            ->assertJsonPath('error.message', 'ストクル の設定で、AI からの利用をオンにしてください');
    }

    public function test_demo_account_is_forbidden(): void
    {
        $demo = $this->makeUser(Tenant::where('name', 'demo')->firstOrFail(), 'read_write', 'demo');
        $this->rpc('tools/list', [], $this->mcpToken($demo))->assertForbidden()->assertJsonPath('error.code', -32001);
    }

    public function test_oauth_access_token(): void
    {
        $this->enableOAuth();
        $res = $this->rpc('tools/list', [], $this->jwt())->assertOk();
        $this->assertCount(8, $res->json('result.tools'));
        $this->toolResult('list_items', [], $this->jwt());
        $this->assertDatabaseHas('mcp_call_logs', ['principal_kind' => 'oauth', 'oauth_client_id' => 'https://claude.ai/oauth/client.json', 'token_id' => null]);

        // OAuth も利用者の設定で絞る
        $this->user->forceFill(['mcp_access' => 'read'])->save();
        $this->assertCount(5, $this->rpc('tools/list', [], $this->jwt())->json('result.tools'));
    }

    public function test_oauth_token_is_rejected_when_claims_do_not_match(): void
    {
        $this->enableOAuth();
        $cases = [
            'other audience' => $this->jwt(['aud' => 'https://task.test/api/v1/mcp']),
            'sso id token' => $this->jwt(['aud' => 'inventory']),
            'issuer without slash' => $this->jwt(['iss' => rtrim(self::ISS, '/')]),
            'expired' => $this->jwt(['exp' => time() - 120]),
            'not yet valid' => $this->jwt(['nbf' => time() + 600]),
            'wrong signature' => $this->jwt([], $this->evilPem),
            'hs256' => JWT::encode(['iss' => self::ISS, 'aud' => self::RESOURCE, 'sub' => 'sub-1', 'exp' => time() + 600], 'secret-secret-secret-secret-secret', 'HS256', 'k1'),
            'alg none' => rtrim(strtr(base64_encode('{"alg":"none","kid":"k1"}'), '+/', '-_'), '=').'.'.rtrim(strtr(base64_encode(json_encode(['iss' => self::ISS, 'aud' => self::RESOURCE, 'sub' => 'sub-1', 'exp' => time() + 600])), '+/', '-_'), '=').'.',
        ];
        foreach ($cases as $label => $jwt) {
            $this->assertSame(401, $this->rpc('tools/list', [], $jwt)->status(), $label);
        }
    }

    public function test_oauth_token_is_ignored_when_issuer_is_not_set(): void
    {
        $this->rpc('tools/list', [], $this->jwt())->assertUnauthorized();
    }

    public function test_oauth_without_linked_account_is_forbidden(): void
    {
        $this->enableOAuth();
        $this->rpc('tools/list', [], $this->jwt(['sub' => 'someone-else']))->assertForbidden()
            ->assertJsonPath('error.message', 'ストクル の設定で SSO のアカウントを連携してください');
    }

    public function test_repeated_auth_failures_are_rate_limited(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->rpc('tools/list', [], 'stk_mcp_wrong'.$i)->assertUnauthorized();
        }
        $this->rpc('tools/list', [], $this->mcpToken())->assertStatus(429)->assertHeader('Retry-After');
    }
}
