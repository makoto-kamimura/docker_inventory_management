<?php

namespace App\Mcp;

use RuntimeException;

/**
 * 業務上のエラー。JSON-RPC のエラーではなく、ツールの結果 (isError: true。content の文字は「[code] 理由」) として返す (README の 11.9 節)。
 * code は not_found / conflict / invalid / forbidden / confirmation_required
 */
class ToolError extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(string $what): self
    {
        return new self('not_found', "{$what}が見つかりません");
    }
}
