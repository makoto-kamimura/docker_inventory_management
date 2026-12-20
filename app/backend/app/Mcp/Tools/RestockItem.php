<?php

namespace App\Mcp\Tools;

use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Item;
use App\Models\User;
use App\Services\Inventory\ItemStock;

class RestockItem extends Tool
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

    public function write(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            'item_id' => ['type' => 'integer', 'minimum' => 1],
            'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ItemStock::MAX_QUANTITY, 'default' => 1],
            'amount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000000, 'description' => '補充金額（円）'],
            'expires_at' => ['type' => 'string', 'format' => 'date', 'description' => '期限（YYYY-MM-DD）'],
        ];
    }

    protected function required(): array
    {
        return ['item_id'];
    }

    public function outputSchema(): array
    {
        return self::obj([
            'item' => self::obj(['id' => self::INT, 'name' => self::STR, 'stock' => self::INT]),
            'change' => self::INT,
        ]);
    }

    public function handle(array $args, User $user): array
    {
        $item = Item::find($args['item_id']) ?? throw ToolError::notFound('品目');
        $quantity = $args['quantity'] ?? 1;
        ItemStock::restock($item, $quantity, $args['amount'] ?? null, $args['expires_at'] ?? null, $user->id, 'mcp');
        $item->refresh();

        return ['item' => ['id' => $item->id, 'name' => $item->name, 'stock' => (int) $item->stock], 'change' => $quantity];
    }
}
