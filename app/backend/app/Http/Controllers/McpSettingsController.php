<?php

namespace App\Http\Controllers;

use App\Mcp\Definition;
use App\Mcp\OAuth;
use App\Models\ApiToken;
use App\Models\McpCallLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 「AI との連携」の設定 (README の 6.1 節・10 章)。本人だけが自分の設定・トークンを扱う。
 * MCP_ENABLED=false なら 404 (画面の欄も出さない)
 */
class McpSettingsController extends Controller
{
    /** 1 人が持てる AI 連携トークンの数 */
    public const MAX_TOKENS = 10;

    public const EXPIRES_IN_DAYS = [30, 90, 365];

    /** 画面の欄の中身: 設定・接続先・トークン・最近の AI からの操作 (直近 50 件) */
    public function show(Request $request): JsonResponse
    {
        if (! config('mcp.enabled')) {
            return response()->json(['enabled' => false]);
        }
        /** @var User $user */
        $user = $request->user();
        $titles = array_map(fn ($t) => $t->title(), Definition::tools());

        return response()->json([
            'enabled' => true,
            'available' => ! $user->isDemo(),
            'access' => $user->mcpAccess(),
            'endpoint' => config('mcp.resource_url'),
            'server_name' => Definition::NAME,
            'oauth' => OAuth::enabled(),
            'tokens' => $user->isDemo() ? [] : $this->tokens($user),
            'calls' => $user->isDemo() ? [] : McpCallLog::where('user_id', $user->id)
                ->orderByDesc('id')->limit(50)->get()
                ->map(fn (McpCallLog $l) => [
                    'id' => $l->id,
                    'created_at' => $l->created_at?->toIso8601String(),
                    'tool' => $l->tool,
                    'title' => $titles[$l->tool] ?? $l->tool,
                    'ok' => $l->ok,
                    'error_code' => $l->error_code,
                ]),
        ]);
    }

    public function setAccess(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        /** @var User $user */
        $user = $request->user();
        if ($user->isDemo()) {
            return response()->json(['message' => Definition::MSG_DEMO], 422);
        }
        $data = $request->validate(['access' => ['required', Rule::in(User::MCP_ACCESS)]]);
        $user->forceFill(['mcp_access' => $data['access']])->save();

        return response()->json(['access' => $user->mcpAccess()]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        return response()->json($this->tokens($request->user()));
    }

    /** トークンを作る。平文はこの応答で 1 回だけ返す */
    public function store(Request $request): JsonResponse
    {
        $this->ensureEnabled();
        /** @var User $user */
        $user = $request->user();
        if ($user->isDemo()) {
            return response()->json(['message' => Definition::MSG_DEMO], 403);
        }
        $data = $request->validate([
            'name' => 'required|string|min:1|max:50',
            'permission' => ['required', Rule::in(array_keys(ApiToken::MCP_ABILITIES))],
            'expires_in_days' => ['required', 'integer', Rule::in(self::EXPIRES_IN_DAYS)],
        ]);
        if ($this->activeTokens($user)->count() >= self::MAX_TOKENS) {
            return response()->json(['message' => 'AI 連携トークンは '.self::MAX_TOKENS.' 個までです。使っていないものを取り消してください'], 422);
        }

        $plain = ApiToken::MCP_PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $token = $user->apiTokens()->create([
            'name' => $data['name'],
            'token' => ApiToken::hash($plain),
            'login_method' => ApiToken::MCP,
            'abilities' => ApiToken::MCP_ABILITIES[$data['permission']],
            'expires_at' => now()->addDays($data['expires_in_days']),
        ]);

        return response()->json(['token' => $plain] + self::present($token), 201);
    }

    /** 取り消す (行を消す。消したトークンはすぐに使えなくなる) */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->ensureEnabled();
        $deleted = $this->activeTokens($request->user())->whereKey($id)->delete();
        if ($deleted === 0) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        return response()->json(['revoked' => true]);
    }

    private function ensureEnabled(): void
    {
        abort_unless(config('mcp.enabled'), 404);
    }

    private function activeTokens(User $user)
    {
        return $user->apiTokens()->where('login_method', ApiToken::MCP);
    }

    private function tokens(User $user): array
    {
        return $this->activeTokens($user)->orderByDesc('id')->get()->map(fn (ApiToken $t) => self::present($t))->all();
    }

    private static function present(ApiToken $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'permission' => $t->mcpPermission(),
            'created_at' => $t->created_at?->toIso8601String(),
            'last_used_at' => $t->last_used_at?->toIso8601String(),
            'expires_at' => $t->expires_at?->toIso8601String(),
            'expired' => $t->isExpired(),
        ];
    }
}
