<?php

namespace App\Mcp\Tools;

use App\Mcp\Tool;
use App\Models\Item;
use App\Models\User;

class ListItems extends Tool
{
    public function name(): string
    {
        return 'list_items';
    }

    public function title(): string
    {
        return '品目を探す';
    }

    public function description(): string
    {
        return '在庫の品目を探す。名前やバーコードの一部・カテゴリ・保管場所・状態（在庫切れ・期限が近い）で絞り込める。品名から ID を知りたいときにも使う。'.self::UNTRUSTED;
    }

    protected function properties(): array
    {
        return [
            'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => '名前・バーコードの部分一致（大文字小文字・全角半角を区別しない）'],
            'category_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'カテゴリで絞る'],
            'storage_location_id' => ['type' => 'integer', 'minimum' => 1, 'description' => '保管場所で絞る'],
            'filter' => ['type' => 'string', 'enum' => ['all', 'out_of_stock', 'expiring_soon'], 'default' => 'all', 'description' => 'expiring_soon は最も早い期限が 30 日以内（期限切れを含む）'],
        ] + self::pagingProperties();
    }

    public function outputSchema(): array
    {
        return self::obj([
            'items' => self::listOf(Present::itemSchema()),
            'total' => self::INT,
            'next_cursor' => self::nullable(self::STR),
        ]);
    }

    public function handle(array $args, User $user): array
    {
        $q = Present::itemQuery()->orderBy('name')->orderBy('id');
        if (isset($args['category_id'])) {
            $q->where('category_id', $args['category_id']);
        }
        if (isset($args['storage_location_id'])) {
            $q->where('storage_location_id', $args['storage_location_id']);
        }
        $items = $q->get();

        if (isset($args['query'])) {
            $needle = self::normalize($args['query']);
            $items = $items->filter(fn (Item $i) => str_contains(self::normalize($i->name), $needle)
                || ($i->barcode !== null && str_contains(self::normalize($i->barcode), $needle)));
        }
        $filter = $args['filter'] ?? 'all';
        if ($filter === 'out_of_stock') {
            $items = $items->filter(fn (Item $i) => $i->stock <= 0);
        } elseif ($filter === 'expiring_soon') {
            $by = Present::expiringBy();
            $items = $items->filter(fn (Item $i) => $i->nearest_expires_at !== null && Present::date($i->nearest_expires_at) <= $by);
        }

        $rows = $items->values()->all();
        [$page, $next] = self::page($rows, $args);

        return [
            'items' => array_map(fn (Item $i) => Present::item($i), $page),
            'total' => count($rows),
            'next_cursor' => $next,
        ];
    }

    /** 大文字小文字・全角半角の違いをなくす (英数・カナを半角→全角カナにそろえる) */
    public static function normalize(string $s): string
    {
        return mb_strtolower(mb_convert_kana($s, 'asKV'));
    }

    public function targetIds(array $args, ?array $result): array
    {
        return array_filter(['category_id' => $args['category_id'] ?? null, 'storage_location_id' => $args['storage_location_id'] ?? null]);
    }
}
