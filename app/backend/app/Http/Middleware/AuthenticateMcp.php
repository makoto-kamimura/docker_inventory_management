<?php

namespace App\Http\Middleware;

use App\Mcp\Definition;
use App\Mcp\OAuth;
use App\Mcp\Principal;
use App\Mcp\Server;
use App\Models\ApiToken;
use App\Models\User;
use App\Services\Sso\Oidc;
use App\Services\Sso\Rejected;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * /api/mcp の主体を決める (README の 10 章)。受けるのは AI 連携トークン (stk_mcp_…) と、
 * MCP_OAUTH_ISSUER を設定したときの認証サーバーのアクセストークン (JWT) だけ。ログインのトークン・Alexa 用のトークンは受けない。
 * AuthenticateToken と同じく、テナントのスコープが効くようにモデルの解決より先に動く (D10)
 */
class AuthenticateMcp implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('mcp.enabled')) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        // ブラウザから別のサイトが呼ぶことを防ぐ。Origin のない要求 (サーバー間の接続) は通す
        $origin = $request->header('Origin');
        if ($origin !== null && ! in_array(strtolower(rtrim($origin, '/')), config('mcp.allowed_origins'), true)) {
            return Server::error(Server::peekId($request), Server::FORBIDDEN, 'この Origin からは使えません', 403);
        }

        $ipKey = 'mcp:authfail:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, (int) config('mcp.auth_failures_per_10min'))) {
            $retry = RateLimiter::availableIn($ipKey);

            return Server::error(Server::peekId($request), Server::RATE_LIMITED, '回数の上限に達しました', 429, null, ['Retry-After' => (string) $retry]);
        }

        $plain = $request->bearerToken();
        if ($plain === null || $plain === '') {
            return $this->unauthorized($request, false);
        }

        $principal = $this->resolve($plain);
        if ($principal === null) {
            RateLimiter::hit($ipKey, 600);

            return $this->unauthorized($request, true);
        }
        if (is_string($principal)) {
            return Server::error(Server::peekId($request), Server::FORBIDDEN, $principal, 403);
        }

        Auth::setUser($principal->user);
        $request->setUserResolver(fn () => $principal->user);
        $request->attributes->set('mcp_principal', $principal);

        return $next($request);
    }

    /**
     * トークンから主体を決める。null は認証の失敗 (401)、文字列は主体が決まったあとに断る理由 (403)
     */
    private function resolve(string $plain): Principal|string|null
    {
        if (str_starts_with($plain, ApiToken::MCP_PREFIX)) {
            $token = ApiToken::where('token', ApiToken::hash($plain))->where('login_method', ApiToken::MCP)->first();
            if ($token === null || $token->isExpired() || $token->user === null) {
                return null;
            }
            $token->forceFill(['last_used_at' => now()])->save();

            return $this->authorize($token->user, 'token', $token->mcpPermission(), $token->id, null);
        }

        if (OAuth::enabled() && OAuth::looksLikeJwt($plain)) {
            try {
                $claims = OAuth::verify($plain);
            } catch (Rejected $e) {
                Log::info('mcp oauth token rejected', ['reason' => $e->reason]);

                return null;
            } catch (Throwable $e) {
                Log::warning('mcp oauth verification failed', ['error' => $e->getMessage()]);

                return null;
            }
            $userId = DB::table('user_identities')->where('provider', Oidc::PROVIDER)->where('subject', $claims['sub'])->value('user_id');
            $user = $userId === null ? null : User::find($userId);
            if ($user === null) {
                return Definition::MSG_SSO_NOT_LINKED;
            }

            // 認証サーバーのアクセストークンは read_write として扱い、利用者の設定で絞る
            return $this->authorize($user, 'oauth', 'read_write', null, OAuth::clientId($claims));
        }

        return null;
    }

    private function authorize(User $user, string $kind, string $tokenPermission, ?int $tokenId, ?string $clientId): Principal|string
    {
        if ($user->isDemo()) {
            return Definition::MSG_DEMO;
        }
        $permission = Principal::effective($user->mcpAccess(), $tokenPermission);
        if ($permission === null) {
            return Definition::MSG_ACCESS_OFF;
        }

        return new Principal($user, $kind, $permission, $tokenId, $clientId);
    }

    private function unauthorized(Request $request, bool $invalid): Response
    {
        $parts = [];
        if (OAuth::enabled()) {
            $parts[] = 'resource_metadata="'.self::metadataUrl().'"';
        }
        if ($invalid) {
            $parts[] = 'error="invalid_token"';
        }
        $header = 'Bearer'.($parts === [] ? '' : ' '.implode(', ', $parts));

        return Server::error(Server::peekId($request), Server::FORBIDDEN, '認証が必要です', 401, null, ['WWW-Authenticate' => $header]);
    }

    /** 保護されたリソースのメタデータの URL (RFC 9728。MCP の URL のパスを付けた形) */
    public static function metadataUrl(): string
    {
        $p = parse_url((string) config('mcp.resource_url'));
        $origin = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');

        return $origin.'/.well-known/oauth-protected-resource'.($p['path'] ?? '');
    }
}
