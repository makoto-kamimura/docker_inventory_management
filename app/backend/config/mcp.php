<?php

// MCP サーバー (AI アシスタントから、利用者本人の権限でストクルを使う窓口)。README の 6.1 節・11.9 節。
// MCP_ENABLED=false (既定) なら /api/mcp と /.well-known/oauth-protected-resource* は 404 で、設定画面の欄も出さない。

$publicBase = rtrim(trim((string) env('PUBLIC_BASE_URL', '')), '/');
$origin = function (string $url): string {
    $p = parse_url($url);
    if (! is_array($p) || empty($p['scheme']) || empty($p['host'])) {
        return '';
    }

    return strtolower($p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : ''));
};
$origins = trim((string) env('MCP_ALLOWED_ORIGINS', ''));

return [
    'enabled' => filter_var(env('MCP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // この MCP サーバーの正規の URL。OAuth のアクセストークンの aud の確認と、保護されたリソースのメタデータの resource に使う。
    // 空なら {PUBLIC_BASE_URL}/api/mcp
    'resource_url' => trim((string) env('MCP_RESOURCE_URL', '')) ?: ($publicBase !== '' ? $publicBase.'/api/mcp' : ''),

    // 認証サーバーの issuer (SSO の OIDC_ISSUER と同じ値)。空なら AI 連携トークンだけを受ける
    'oauth_issuer' => trim((string) env('MCP_OAUTH_ISSUER', '')),

    // Origin ヘッダーを許すオリジン (カンマか空白で区切る)。空ならアプリの公開オリジン
    'allowed_origins' => $origins !== ''
        ? array_values(array_filter(array_map(fn ($o) => strtolower(rtrim($o, '/')), preg_split('/[\s,]+/', $origins))))
        : array_values(array_filter([$origin($publicBase)])),

    'rate_per_minute' => (int) env('MCP_RATE_PER_MINUTE', 60),
    'write_rate_per_minute' => (int) env('MCP_WRITE_RATE_PER_MINUTE', 20),
    'rate_per_day' => (int) env('MCP_RATE_PER_DAY', 1000),
    // 接続元の IP ごとの認証の失敗 (10 分あたり)
    'auth_failures_per_10min' => 20,

    // serverInfo の version
    'server_version' => (string) env('APP_VERSION', '1.0.0'),
];
