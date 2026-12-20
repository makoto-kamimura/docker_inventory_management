<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// MCP サーバー (README の 11.9 節・12 章)。api_tokens.login_method に mcp、item_histories.source に mcp が入るようになるが、
// どちらも文字列の列なので変えない
return new class extends Migration
{
    public function up(): void
    {
        // AI からの利用 (off / read / read_write)。本人だけが変えられる
        Schema::table('users', function (Blueprint $table) {
            $table->string('mcp_access', 16)->default('off');
        });

        // tools/call の記録。引数と結果の本文は残さない。90 日で消す
        Schema::create('mcp_call_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('principal_kind', 8);
            $table->unsignedBigInteger('token_id')->nullable();
            $table->string('oauth_client_id', 255)->nullable();
            $table->string('tool', 64);
            $table->boolean('ok');
            $table->string('error_code', 32)->nullable();
            $table->json('target_ids')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'created_at']);
        });

        // 書くツールのべき等のキー。24 時間で消す
        Schema::create('mcp_idempotency_keys', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tool', 64);
            $table->uuid('request_id');
            $table->json('result');
            $table->timestamp('created_at')->useCurrent()->index();
            $table->primary(['user_id', 'tool', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_idempotency_keys');
        Schema::dropIfExists('mcp_call_logs');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('mcp_access'));
    }
};
