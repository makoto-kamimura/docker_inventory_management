<?php

namespace App\Mcp\Tools;

use App\Models\Item;
use App\Models\User;
use App\Services\Inventory\ItemStock;

class RestockItem extends StockChangeTool
{
    public function name(): string
    {
        return 'restock_item';
    }

    public function title(): string
    {
        return '補充する（在庫を増やす）';
    }

    public function description(): string
    {
        return '在庫を指定した個数だけ増やし、履歴を残す。在庫 0 からの補充では、分かれば補充金額と期限も記録する。品名しか分からないときは先に list_items で探す。';
    }

    protected function extraProperties(): array
    {
        return [
            'amount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000000, 'description' => '補充金額（円）'],
            'expires_at' => ['type' => 'string', 'format' => 'date', 'description' => '期限（YYYY-MM-DD）'],
        ];
    }

    protected function sign(): int
    {
        return 1;
    }

    protected function change(Item $item, int $quantity, array $args, User $user): void
    {
        ItemStock::restock($item, $quantity, $args['amount'] ?? null, $args['expires_at'] ?? null, $user->id, 'mcp');
    }
}
