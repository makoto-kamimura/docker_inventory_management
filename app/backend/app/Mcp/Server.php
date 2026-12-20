<?php

namespace App\Mcp;

use App\Models\McpCallLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * MCP の入口 (JSON-RPC 2.0)。HTTP の検査・版の判定・メソッドの振り分け・回数の制限・記録 (README の 11.9 節)。
 * 2026-07-28 (要求ごとに版を伝える。initialize もセッションもない) と、2025-11-25・2025-06-18 (initialize から始める) を
 * 同じ URL で受ける
 */
class Server
{
    public const VERSION = '2026-07-28';

    public const LEGACY_VERSIONS = ['2025-11-25', '2025-06-18'];

    public const MAX_BODY = 1048576;

    public const HEADER_MISMATCH = -32020;

    public const UNSUPPORTED_VERSION = -32022;

    /** 主体が決まったあとに断る (403) */
    public const FORBIDDEN = -32001;

    /** 回数の上限 (429) */
    public const RATE_LIMITED = -32000;

    public static function supportedVersions(): array
    {
        return [self::VERSION, ...self::LEGACY_VERSIONS];
    }

    // ---------------------------------------------------------------------
    // 応答の組み立て
    // ---------------------------------------------------------------------

    public static function json(array $payload, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($payload, $status, $headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function error(mixed $id, int $code, string $message, int $status = 200, mixed $data = null, array $headers = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }

        return self::json(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error], $status, $headers);
    }

    /** 本文の id (読めなければ null)。認証の段階で断るときにも、要求の id を返すため */
    public static function peekId(Request $request): mixed
    {
        $raw = $request->getContent();
        if ($raw === '' || strlen($raw) > self::MAX_BODY) {
            return null;
        }
        $msg = json_decode($raw, true, 64);
        $id = is_array($msg) ? ($msg['id'] ?? null) : null;

        return is_string($id) || is_int($id) ? $id : null;
    }

    // ---------------------------------------------------------------------
    // 要求の処理
    // ---------------------------------------------------------------------

    public static function handle(Request $request, Principal $principal): Response
    {
        $raw = $request->getContent();
        if (strlen($raw) > self::MAX_BODY) {
            return self::error(null, -32600, '本文が大きすぎます (1 MiB まで)', 413);
        }
        $accept = strtolower((string) $request->header('Accept', ''));
        if (! str_contains($accept, 'application/json') && ! str_contains($accept, '*/*')) {
            return self::error(null, -32600, 'Accept に application/json を含めてください', 406);
        }
        if (! str_starts_with(strtolower((string) $request->header('Content-Type', '')), 'application/json')) {
            return self::error(null, -32600, 'Content-Type は application/json にしてください', 415);
        }

        $msg = json_decode($raw, true, 64);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return self::error(null, -32700, 'Parse error', 400);
        }
        if (is_array($msg) && $msg !== [] && array_is_list($msg)) {
            return self::error(null, -32600, 'バッチ (配列) の要求は受け付けません', 400);
        }
        if (! is_array($msg) || ($msg['jsonrpc'] ?? null) !== '2.0' || ! is_string($msg['method'] ?? null)) {
            return self::error(null, -32600, 'Invalid Request', 400);
        }

        // 通知 (id のない要求) は受け取るだけ
        if (! array_key_exists('id', $msg)) {
            return response('', 202);
        }
        $id = $msg['id'];
        if (! is_string($id) && ! is_int($id)) {
            return self::error(null, -32600, 'Invalid Request', 400);
        }
        $method = $msg['method'];
        $params = $msg['params'] ?? [];
        if (! is_array($params) || ($params !== [] && array_is_list($params))) {
            return self::error($id, -32602, 'params はオブジェクトにしてください', 400);
        }

        if ($limited = self::limit($id, $principal, 'all')) {
            return $limited;
        }
        self::maybePrune();

        // 旧方式の初期化
        if ($method === 'initialize') {
            $requested = $params['protocolVersion'] ?? null;

            return self::result($id, [
                'protocolVersion' => in_array($requested, self::LEGACY_VERSIONS, true) ? $requested : self::LEGACY_VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => Definition::serverInfo(),
                'instructions' => Definition::INSTRUCTIONS,
            ], false);
        }

        // 版の判定
        $header = $request->header('MCP-Protocol-Version');
        $meta = $params['_meta']['io.modelcontextprotocol/protocolVersion'] ?? null;
        if ($header !== null && $meta !== null && $header !== $meta) {
            return self::error($id, self::HEADER_MISMATCH, 'MCP-Protocol-Version ヘッダーと _meta の版が違います', 400);
        }
        $version = $header ?? $meta;
        $modern = false;
        if ($version !== null && ! in_array($version, self::LEGACY_VERSIONS, true)) {
            if ($version !== self::VERSION) {
                return self::error($id, self::UNSUPPORTED_VERSION, 'この版には対応していません', 400, [
                    'supported' => self::supportedVersions(),
                    'requested' => is_scalar($version) ? (string) $version : '',
                ]);
            }
            $modern = true;
            if ($request->header('Mcp-Method') !== $method) {
                return self::error($id, self::HEADER_MISMATCH, 'Mcp-Method ヘッダーが本文の method と違います', 400);
            }
            if ($method === 'tools/call' && $request->header('Mcp-Name') !== ($params['name'] ?? null)) {
                return self::error($id, self::HEADER_MISMATCH, 'Mcp-Name ヘッダーが本文の params.name と違います', 400);
            }
        }

        return match (true) {
            $method === 'server/discover' && $modern => self::result($id, [
                'supportedVersions' => self::supportedVersions(),
                'capabilities' => ['tools' => new \stdClass],
                'instructions' => Definition::INSTRUCTIONS,
                'ttlMs' => 3600000,
                'cacheScope' => 'private',
            ], true),
            $method === 'tools/list' => self::result($id, ['tools' => self::listTools($principal)] + ($modern ? ['ttlMs' => 300000, 'cacheScope' => 'private'] : []), $modern),
            $method === 'tools/call' => self::callTool($id, $params, $principal, $modern),
            $method === 'ping' && ! $modern => self::result($id, [], false),
            default => self::error($id, -32601, "Method not found: {$method}", $modern ? 404 : 200),
        };
    }

    private static function result(mixed $id, array $result, bool $modern): JsonResponse
    {
        if ($modern) {
            $result = ['resultType' => 'complete'] + $result;
            $result['_meta'] = ['io.modelcontextprotocol/serverInfo' => Definition::serverInfo()];
        }

        return self::json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new \stdClass : $result]);
    }

    /** 実際の権限で使えるツール */
    private static function available(Principal $principal): array
    {
        return array_filter(Definition::tools(), fn (Tool $t) => ! $t->write() || $principal->canWrite());
    }

    private static function listTools(Principal $principal): array
    {
        return array_values(array_map(fn (Tool $t) => $t->definition(), self::available($principal)));
    }

    private static function callTool(mixed $id, array $params, Principal $principal, bool $modern): JsonResponse
    {
        $name = $params['name'] ?? null;
        $tool = is_string($name) ? (self::available($principal)[$name] ?? null) : null;
        if ($tool === null) {
            return self::error($id, -32602, 'Unknown tool: '.(is_string($name) ? $name : ''));
        }
        $args = $params['arguments'] ?? [];
        if (! is_array($args) || ($args !== [] && array_is_list($args))) {
            return self::error($id, -32602, 'arguments はオブジェクトにしてください');
        }
        $errors = Schema::validate($args, $tool->inputSchema());
        if ($errors !== []) {
            return self::error($id, -32602, '引数が正しくありません: '.$errors[0]['path'].' '.$errors[0]['message'], 200, ['errors' => $errors]);
        }

        $user = $principal->user;
        $requestId = $tool->write() ? ($args['request_id'] ?? null) : null;
        unset($args['request_id']);

        if ($tool->write()) {
            if ($limited = self::limit($id, $principal, 'write')) {
                return $limited;
            }
            if ($requestId !== null) {
                $stored = DB::table('mcp_idempotency_keys')
                    ->where('user_id', $user->id)->where('tool', $tool->name())->where('request_id', strtolower($requestId))
                    ->where('created_at', '>', now()->subDay())
                    ->value('result');
                if ($stored !== null) {
                    return self::result($id, json_decode($stored, true), $modern);
                }
            }
        }

        $started = hrtime(true);
        $structured = null;
        $errorCode = null;
        try {
            $structured = $tool->handle($args, $user);
            $result = [
                'content' => [['type' => 'text', 'text' => json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
                'structuredContent' => $structured,
                'isError' => false,
            ];
        } catch (ToolError $e) {
            $errorCode = $e->errorCode;
            // structuredContent は付けない。公式の SDK は、あれば isError でも outputSchema で検査するため (README の D28)
            $result = [
                'content' => [['type' => 'text', 'text' => "[{$e->errorCode}] ".$e->getMessage()]],
                'isError' => true,
            ];
        } catch (Throwable $e) {
            $ref = (string) Str::uuid();
            Log::error('mcp tool failed', ['ref' => $ref, 'tool' => $tool->name(), 'user_id' => $user->id, 'exception' => $e]);
            self::record($principal, $tool, $args, null, 'internal', $started);

            return self::error($id, -32603, 'Internal error', 200, ['request_id' => $ref]);
        }

        if ($requestId !== null) {
            DB::table('mcp_idempotency_keys')->insertOrIgnore([
                'user_id' => $user->id,
                'tool' => $tool->name(),
                'request_id' => strtolower($requestId),
                'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
            ]);
        }
        self::record($principal, $tool, $args, $structured, $errorCode, $started);

        return self::result($id, $result, $modern);
    }

    private static function record(Principal $principal, Tool $tool, array $args, ?array $structured, ?string $errorCode, int $started): void
    {
        $targets = $tool->targetIds($args, $structured);
        McpCallLog::create([
            'user_id' => $principal->user->id,
            'principal_kind' => $principal->kind,
            'token_id' => $principal->tokenId,
            'oauth_client_id' => $principal->oauthClientId,
            'tool' => $tool->name(),
            'ok' => $errorCode === null,
            'error_code' => $errorCode,
            'target_ids' => $targets === [] ? null : $targets,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ]);
    }

    // ---------------------------------------------------------------------
    // 回数の制限と掃除
    // ---------------------------------------------------------------------

    private static function limit(mixed $id, Principal $principal, string $kind): ?JsonResponse
    {
        $uid = $principal->user->id;
        $rules = $kind === 'write'
            ? [["mcp:w:{$uid}", (int) config('mcp.write_rate_per_minute'), 60]]
            : [["mcp:m:{$uid}", (int) config('mcp.rate_per_minute'), 60], ["mcp:d:{$uid}", (int) config('mcp.rate_per_day'), 86400]];
        foreach ($rules as [$key, $max, $decay]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $retry = RateLimiter::availableIn($key);

                return self::error($id, self::RATE_LIMITED, '回数の上限に達しました', 429, ['retry_after' => $retry], ['Retry-After' => (string) $retry]);
            }
        }
        foreach ($rules as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }

        return null;
    }

    /** 記録 (90 日) とべき等のキー (24 時間) を消す。定期処理 (mcp:prune) がない環境でも溜まらないよう、要求の 1% で行う */
    private static function maybePrune(): void
    {
        if (random_int(1, 100) === 1) {
            self::prune();
        }
    }

    public static function prune(): array
    {
        return [
            'logs' => DB::table('mcp_call_logs')->where('created_at', '<', now()->subDays(90))->delete(),
            'keys' => DB::table('mcp_idempotency_keys')->where('created_at', '<', now()->subDay())->delete(),
        ];
    }
}
