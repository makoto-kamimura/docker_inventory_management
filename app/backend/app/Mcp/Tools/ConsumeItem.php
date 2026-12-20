<?php

namespace App\Mcp\Tools;

use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Item;
use App\Models\User;
use App\Services\Inventory\ItemStock;

class ConsumeItem extends Tool
{
    /** これ以上の個数は利用者に確かめてから (Alexa の D14 と同じ考え方) */
    public const CONFIRM_FROM = 10;

    public function name(): string
    {
        return 'consume_item';
    }

    public function title(): string
    {
        return '払い出す（在庫を減らす）';
    }

    public function description(): string
    {
        return '在庫を指定した個数だけ減らし、履歴を残す。品名しか分からないときは先に list_items で探し、候補が複数あれば利用者に確かめる。10 個以上は利用者に確かめてから confirmed_by_user を true にする。';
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
            'confirmed_by_user' => ['type' => 'boolean', 'description' => 'quantity が 10 以上のとき、利用者に確かめたうえで true にする'],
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
        if ($quantity >= self::CONFIRM_FROM && ($args['confirmed_by_user'] ?? false) !== true) {
            throw new ToolError('confirmation_required', "利用者に「{$item->name}」を {$quantity} 個払い出すことを確かめてから、confirmed_by_user を true にして呼び直してください");
        }
        if (! ItemStock::consume($item, $quantity, $user->id, 'mcp')) {
            $left = (int) $item->fresh()->stock;
            throw new ToolError('conflict', "在庫が足りません（残り {$left} 個）");
        }
        $item->refresh();

        return ['item' => ['id' => $item->id, 'name' => $item->name, 'stock' => (int) $item->stock], 'change' => -$quantity];
    }
}
