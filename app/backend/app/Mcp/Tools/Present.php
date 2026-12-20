<?php

namespace App\Mcp\Tools;

use App\Models\Item;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** ツールの結果の組み立て (品目の形・日時・日付) */
class Present
{
    /** 一覧と同じ付加情報 (平均の補充金額・最も早い期限) を付けて品目を読む。GET /api/items と同じ */
    public static function itemQuery(): Builder
    {
        return Item::with(['category', 'group', 'storageLocation'])
            ->withAvg(['histories as avg_amount' => fn ($q) => $q->whereNotNull('amount')], 'amount')
            ->withMin(['histories as nearest_expires_at' => fn ($q) => $q->whereNotNull('expires_at')], 'expires_at');
    }

    public static function item(Item $item): array
    {
        return [
            'id' => $item->id,
            'name' => $item->name,
            'stock' => (int) $item->stock,
            'category' => $item->category ? ['id' => $item->category->id, 'name' => $item->category->name] : null,
            'group' => $item->group ? ['id' => $item->group->id, 'name' => $item->group->name] : null,
            'storage_location' => $item->storageLocation ? ['id' => $item->storageLocation->id, 'description' => $item->storageLocation->description] : null,
            'barcode' => $item->barcode,
            'avg_amount' => $item->avg_amount === null ? null : (int) round((float) $item->avg_amount),
            'nearest_expires_at' => self::date($item->nearest_expires_at),
        ];
    }

    public static function itemSchema(): array
    {
        $ref = fn (string $label) => ['type' => ['object', 'null'], 'properties' => ['id' => ['type' => 'integer'], $label => ['type' => 'string']]];

        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'stock' => ['type' => 'integer'],
                'category' => $ref('name'),
                'group' => $ref('name'),
                'storage_location' => $ref('description'),
                'barcode' => ['type' => ['string', 'null']],
                'avg_amount' => ['type' => ['integer', 'null'], 'description' => '補充金額の平均 (円)'],
                'nearest_expires_at' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => '最も早い期限'],
            ],
            'required' => ['id', 'name', 'stock', 'category', 'group', 'storage_location', 'barcode', 'avg_amount', 'nearest_expires_at'],
        ];
    }

    public static function date(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        return substr((string) ($v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v), 0, 10);
    }

    /** オフセット付きの ISO 8601 (アプリのタイムゾーン) */
    public static function datetime(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        return Carbon::parse($v)->setTimezone(config('app.timezone'))->toIso8601String();
    }

    /** 期限が近いとみなす日 (今日から 30 日。README の 11.2 節) */
    public static function expiringBy(): string
    {
        return now()->setTimezone(config('app.timezone'))->addDays(30)->toDateString();
    }
}
