<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** MCP の tools/call の記録 (引数と結果の本文は残さない。README の 11.9 節) */
class McpCallLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'principal_kind', 'token_id', 'oauth_client_id', 'tool', 'ok', 'error_code', 'target_ids', 'duration_ms'];

    protected function casts(): array
    {
        return [
            'ok' => 'boolean',
            'target_ids' => 'array',
        ];
    }
}
