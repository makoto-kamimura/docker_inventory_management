<?php

namespace App\Mcp\Tools;

use App\Mcp\Tool;
use App\Models\Item;
use App\Models\User;

class GetStockSummary extends Tool
{
    private const MAX = 50;

    public function name(): string
    {
        return 'get_stock_summary';
    }

    public function title(): string
    {
        return '在庫の状況のまとめ';
    }

    public function description(): string
    {
        return '在庫切れの品目と、期限が 30 日以内の品目をまとめて返す。「足りない物は？」「期限が近い物は？」に使う。'.self::UNTRUSTED;
    }

    protected function properties(): array
    {
        return [];
    }

    public function outputSchema(): array
    {
        return self::obj([
            'items_count' => self::INT,
            'out_of_stock' => self::listOf(self::obj(['id' => self::INT, 'name' => self::STR, 'category_name' => self::nullable(self::STR)])),
            'expiring_soon' => self::listOf(self::obj(['id' => self::INT, 'name' => self::STR, 'stock' => self::INT, 'nearest_expires_at' => ['type' => 'string', 'format' => 'date']])),
            'out_of_stock_count' => self::INT,
            'expiring_soon_count' => self::INT,
        ]);
    }

    public function handle(array $args, User $user): array
    {
        $items = Present::itemQuery()->orderBy('name')->orderBy('id')->get();
        $out = $items->filter(fn (Item $i) => $i->stock <= 0)->values();
        $by = Present::expiringBy();
        $expiring = $items
            ->filter(fn (Item $i) => $i->nearest_expires_at !== null && Present::date($i->nearest_expires_at) <= $by)
            ->sortBy(fn (Item $i) => Present::date($i->nearest_expires_at).sprintf('%010d', $i->id))
            ->values();

        return [
            'items_count' => $items->count(),
            'out_of_stock' => $out->take(self::MAX)->map(fn (Item $i) => ['id' => $i->id, 'name' => $i->name, 'category_name' => $i->category?->name])->all(),
            'expiring_soon' => $expiring->take(self::MAX)->map(fn (Item $i) => [
                'id' => $i->id, 'name' => $i->name, 'stock' => (int) $i->stock, 'nearest_expires_at' => Present::date($i->nearest_expires_at),
            ])->all(),
            'out_of_stock_count' => $out->count(),
            'expiring_soon_count' => $expiring->count(),
        ];
    }
}
