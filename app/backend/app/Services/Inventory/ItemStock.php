<?php

namespace App\Services\Inventory;

use App\Models\Item;

/**
 * 品目の作成と在庫の増減。画面の API (ItemController) と MCP のツールが同じ処理を通る (README の 6 章 F-02〜F-04)。
 * テナントの絞り込みは、モデルのグローバルスコープ (BelongsToTenant) が認証中の利用者で行う
 */
class ItemStock
{
    /** 一度に増減できる個数の上限 (言い間違い・聞き間違いで大きく動かさないため) */
    public const MAX_QUANTITY = 99;

    /**
     * 品目を作り、初期の在庫が 1 以上なら履歴を残す。$data は検査済みであること
     *
     * @param  array{name: string, category_id: int, stock: int, barcode?: ?string, group_id?: ?int, storage_location_id?: ?int, amount?: ?int, expires_at?: ?string}  $data
     */
    public static function create(array $data, ?int $userId, ?string $source = null): Item
    {
        $amount = $data['amount'] ?? null;
        $expiresAt = $data['expires_at'] ?? null;
        unset($data['amount'], $data['expires_at']);

        $item = Item::create($data);

        if ($item->stock > 0) {
            $item->histories()->create([
                'change' => $item->stock,
                'amount' => $amount,
                'expires_at' => $expiresAt,
                'user_id' => $userId,
                'source' => $source,
            ]);
        }

        return $item;
    }

    /**
     * 在庫を減らす。在庫の確認と減算を 1 つの UPDATE で行い、同時の払い出しで在庫が負にならないようにする。
     * 在庫が足りなければ false を返し、何も変えない
     */
    public static function consume(Item $item, int $quantity, ?int $userId, ?string $source = null): bool
    {
        $updated = Item::whereKey($item->id)
            ->where('stock', '>=', $quantity)
            ->decrement('stock', $quantity);

        if ($updated === 0) {
            return false;
        }

        $item->histories()->create([
            'change' => -$quantity,
            'user_id' => $userId,
            'source' => $source,
        ]);

        return true;
    }

    /** 在庫を増やす。補充金額と期限は、渡されたときだけ履歴に残す */
    public static function restock(Item $item, int $quantity, ?int $amount, ?string $expiresAt, ?int $userId, ?string $source = null): void
    {
        $item->increment('stock', $quantity);
        $item->histories()->create([
            'change' => $quantity,
            'amount' => $amount,
            'expires_at' => $expiresAt,
            'user_id' => $userId,
            'source' => $source,
        ]);
    }
}
