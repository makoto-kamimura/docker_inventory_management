<?php

namespace App\Mcp\Tools;

use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Item;
use App\Models\User;
use App\Services\Inventory\ItemStock;

/** 在庫の数を変えるツール (払い出し・補充) に共通の形 */
abstract class StockChangeTool extends Tool
{
    /** item_id と quantity のほかの引数 */
    abstract protected function extraProperties(): array;

    /** 在庫を変えて履歴を残す。変えられないときは ToolError を投げる */
    abstract protected function change(Item $item, int $quantity, array $args, User $user): void;

    /** 増やすツールは 1、減らすツールは -1 */
    abstract protected function sign(): int;

    public function write(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            'item_id' => ['type' => 'integer', 'minimum' => 1],
            'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ItemStock::MAX_QUANTITY, 'default' => 1],
            ...$this->extraProperties(),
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
        $this->change($item, $quantity, $args, $user);
        $item->refresh();

        return ['item' => ['id' => $item->id, 'name' => $item->name, 'stock' => (int) $item->stock], 'change' => $this->sign() * $quantity];
    }
}
