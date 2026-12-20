<?php

namespace App\Mcp;

use App\Services\Sso\Oidc;
use App\Services\Sso\Rejected;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * 認証サーバーが MCP クライアントに発行したアクセストークン (JWT) の検証 (README の 10 章)。
 * MCP_OAUTH_ISSUER を設定したときだけ使う。公開鍵は認証サーバーの OIDC ディスカバリーの jwks_uri から読む
 */
class OAuth
{
    private const CACHE_TTL = 3600;

    /** 知らない kid のときに公開鍵を読み直してよい最短の間隔 (秒) */
    private const JWKS_FORCE_REFRESH_MIN = 60;

    private const LEEWAY = 60;

    private const ALLOWED_ALGS = ['RS256', 'RS384', 'RS512', 'PS256', 'PS384', 'PS512', 'ES256', 'EdDSA'];

    public static function enabled(): bool
    {
        return config('mcp.oauth_issuer') !== '';
    }

    public static function looksLikeJwt(string $token): bool
    {
        return substr_count($token, '.') === 2;
    }

    /**
     * 署名・iss・aud・exp・nbf を確かめて claims を返す
     *
     * @throws Rejected
     */
    public static function verify(string $jwt): array
    {
        try {
            return self::check($jwt, self::jwks(false));
        } catch (Rejected $e) {
            if ($e->reason !== 'unknown_kid') {
                throw $e;
            }

            return self::check($jwt, self::jwks(true));
        }
    }

    /**
     * @param  array<string, Key>  $keys
     *
     * @throws Rejected
     */
    public static function check(string $jwt, array $keys): array
    {
        $h = Oidc::header($jwt) ?? throw new Rejected('header');
        $alg = (string) ($h['alg'] ?? '');
        if (! in_array($alg, self::ALLOWED_ALGS, true)) {
            throw new Rejected('alg');
        }
        $kid = (string) ($h['kid'] ?? '');
        if ($kid === '' || ! isset($keys[$kid])) {
            throw new Rejected('unknown_kid');
        }
        if ($keys[$kid]->getAlgorithm() !== $alg) {
            throw new Rejected('alg_mismatch');
        }

        JWT::$leeway = self::LEEWAY;
        try {
            $claims = (array) JWT::decode($jwt, $keys);
        } catch (\Firebase\JWT\ExpiredException) {
            throw new Rejected('exp');
        } catch (\Firebase\JWT\BeforeValidException) {
            throw new Rejected('nbf');
        } catch (\Firebase\JWT\SignatureInvalidException) {
            throw new Rejected('signature');
        } catch (Throwable) {
            throw new Rejected('claims');
        }

        if (! isset($claims['exp'])) {
            throw new Rejected('exp');
        }
        // 末尾の / も含めて完全に一致すること
        if (($claims['iss'] ?? null) !== config('mcp.oauth_issuer')) {
            throw new Rejected('iss');
        }
        // 自分の MCP の URL が対象に入っていること (ほかのアプリ向けのトークン・SSO の ID トークンを受けない)
        $aud = $claims['aud'] ?? null;
        $auds = is_array($aud) ? $aud : [$aud];
        $resource = (string) config('mcp.resource_url');
        if ($resource === '' || ! in_array($resource, $auds, true)) {
            throw new Rejected('aud');
        }
        $sub = $claims['sub'] ?? '';
        if (! is_string($sub) || $sub === '' || strlen($sub) > 255) {
            throw new Rejected('sub');
        }

        return $claims;
    }

    /** 記録に残すクライアントの ID (azp か client_id) */
    public static function clientId(array $claims): ?string
    {
        $id = $claims['azp'] ?? $claims['client_id'] ?? null;

        return is_string($id) ? mb_substr($id, 0, 255) : null;
    }

    /** @return array<string, Key> */
    private static function jwks(bool $force): array
    {
        $cached = Cache::get('mcp:oauth:jwks');
        $fetchedAt = (int) Cache::get('mcp:oauth:jwks_at', 0);
        $age = now()->getTimestamp() - $fetchedAt;
        if (is_array($cached) && (! $force ? $age < self::CACHE_TTL : $age < self::JWKS_FORCE_REFRESH_MIN)) {
            return Oidc::parseJwks($cached);
        }
        $raw = self::getJson(self::metadata()['jwks_uri']);
        if (Oidc::parseJwks($raw) === []) {
            throw new RuntimeException('JWKS has no usable keys');
        }
        Cache::put('mcp:oauth:jwks', $raw, self::CACHE_TTL);
        Cache::put('mcp:oauth:jwks_at', now()->getTimestamp(), self::CACHE_TTL);

        return Oidc::parseJwks($raw);
    }

    private static function metadata(): array
    {
        return Cache::remember('mcp:oauth:metadata', self::CACHE_TTL, function () {
            $issuer = (string) config('mcp.oauth_issuer');
            $meta = self::getJson(rtrim($issuer, '/').'/.well-known/openid-configuration');
            if (! is_string($meta['jwks_uri'] ?? null) || ! Oidc::sameIssuer((string) ($meta['issuer'] ?? ''), $issuer)) {
                throw new RuntimeException('discovery document does not match MCP_OAUTH_ISSUER');
            }

            return $meta;
        });
    }

    private static function getJson(string $url): array
    {
        $res = Http::timeout(10)->withOptions(['allow_redirects' => false])->acceptJson()->get($url);
        if (! $res->successful() || ! is_array($res->json())) {
            throw new RuntimeException("GET {$url} returned {$res->status()}");
        }

        return $res->json();
    }
}
