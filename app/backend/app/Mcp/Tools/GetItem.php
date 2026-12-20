<?php

namespace App\Mcp\Tools;

use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\ItemHistory;
use App\Models\User;

class GetItem extends Tool
{
    public function name(): string
    {
        return 'get_item';
    }

    public function title(): string
    {
        return '品目の詳細と履歴';
    }

    public function description(): string
    {
        return '品目 1 つの在庫・分類と、最近の増減の履歴（誰がいつ何個・金額・期限・AI や Alexa からの操作か）を返す。'.self::UNTRUSTED;
    }

    protected function properties(): array
    {
        return ['item_id' => ['type' => 'integer', 'minimum' => 1, 'description' => '品目の ID（list_items で調べる）']];
    }

    protected function required(): array
    {
        return ['item_id'];
    }

    public function outputSchema(): array
    {
        return self::obj([
            'item' => Present::itemSchema(),
            'histories' => self::listOf(self::obj([
                'changed_at' => ['type' => 'string', 'format' => 'date-time'],
                'change' => self::INT,
                'user_name' => self::nullable(self::STR),
                'amount' => self::nullable(self::INT),
                'expires_at' => ['type' => ['string', 'null'], 'format' => 'date'],
                'source' => ['type' => ['string', 'null'], 'enum' => ['alexa', 'mcp', null], 'description' => '画面からの操作は null'],
            ])),
        ]);
    }

    public function handle(array $args, User $user): array
    {
        $item = Present::itemQuery()->find($args['item_id']) ?? throw ToolError::notFound('品目');
        $histories = $item->histories()->with('user:id,name')->orderByDesc('id')->limit(20)->get();

        return [
            'item' => Present::item($item),
            'histories' => $histories->map(fn (ItemHistory $h) => [
                'changed_at' => Present::datetime($h->changed_at),
                'change' => (int) $h->change,
                'user_name' => $h->user?->name,
                'amount' => $h->amount === null ? null : (int) $h->amount,
                'expires_at' => Present::date($h->expires_at),
                'source' => in_array($h->source, ['alexa', 'mcp'], true) ? $h->source : null,
            ])->all(),
        ];
    }
}
