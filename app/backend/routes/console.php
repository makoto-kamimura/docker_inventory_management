<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// MCP の記録 (90 日) とべき等のキー (24 時間) を消す。定期処理を動かしていない環境でも、MCP の要求の 1% で同じ掃除をする
Artisan::command('mcp:prune', function () {
    $n = \App\Mcp\Server::prune();
    $this->info("mcp_call_logs: {$n['logs']} 件、mcp_idempotency_keys: {$n['keys']} 件を消しました");
})->purpose('MCP の古い記録とべき等のキーを消す');

\Illuminate\Support\Facades\Schedule::command('mcp:prune')->daily();
