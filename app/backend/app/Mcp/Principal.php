<?php

namespace App\Mcp;

use App\Models\User;

/** ツールを呼んだ人。トークンから決まる利用者と、実際の権限 (利用者の設定とトークンの権限の弱い方) */
class Principal
{
    public function __construct(
        public readonly User $user,
        /** token (AI 連携トークン) / oauth (認証サーバーのアクセストークン) */
        public readonly string $kind,
        /** read / read_write */
        public readonly string $permission,
        public readonly ?int $tokenId = null,
        public readonly ?string $oauthClientId = null,
    ) {}

    public function canWrite(): bool
    {
        return $this->permission === 'read_write';
    }

    /** 利用者の設定とトークンの権限から、実際の権限を決める。null は使えない (設定が off) */
    public static function effective(string $userAccess, string $tokenPermission): ?string
    {
        return match (true) {
            $userAccess === 'off' => null,
            $userAccess === 'read' || $tokenPermission === 'read' => 'read',
            default => 'read_write',
        };
    }
}
