<?php

namespace App\Mcp\Tools;

use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemGroup;
use App\Models\StorageLocation;
use App\Models\User;
use App\Services\Inventory\ItemStock;

class CreateItem extends Tool
{
    public function name(): string
    {
        return 'create_item';
    }

    public function title(): string
    {
        return '品目を追加する';
    }

    public function description(): string
    {
        return '新しい品目を登録する。カテゴリの ID は list_masters で調べる。同じ名前の品目がすでにないか、先に list_items で確かめる。';
    }

    public function write(): bool
    {
        return true;
    }

    protected function properties(): array
    {
        return [
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
            'category_id' => ['type' => 'integer', 'minimum' => 1],
            'stock' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999, 'description' => '初期の在庫'],
            'barcode' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'ほかの品目と重ならないこと'],
            'group_id' => ['type' => 'integer', 'minimum' => 1],
            'storage_location_id' => ['type' => 'integer', 'minimum' => 1],
            'amount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000000, 'description' => '補充金額（円）。初期の在庫が 1 以上のときだけ履歴に残る'],
            'expires_at' => ['type' => 'string', 'format' => 'date', 'description' => '期限（YYYY-MM-DD）'],
        ];
    }

    protected function required(): array
    {
        return ['name', 'category_id', 'stock'];
    }

    public function outputSchema(): array
    {
        return self::obj(['item' => Present::itemSchema()]);
    }

    public function handle(array $args, User $user): array
    {
        // 存在とテナントの確認 (ほかのテナントの ID は存在しない ID と同じに扱う)
        if (Category::find($args['category_id']) === null) {
            throw new ToolError('invalid', 'カテゴリが見つかりません。list_masters で ID を調べてください');
        }
        if (isset($args['group_id']) && ItemGroup::find($args['group_id']) === null) {
            throw new ToolError('invalid', 'グループが見つかりません。list_masters で ID を調べてください');
        }
        if (isset($args['storage_location_id']) && StorageLocation::find($args['storage_location_id']) === null) {
            throw new ToolError('invalid', '保管場所が見つかりません。list_masters で ID を調べてください');
        }
        if (isset($args['barcode']) && Item::where('barcode', $args['barcode'])->exists()) {
            throw new ToolError('invalid', 'このバーコードは、すでにほかの品目で使われています');
        }

        $item = ItemStock::create([
            'name' => $args['name'],
            'category_id' => $args['category_id'],
            'stock' => $args['stock'],
            'barcode' => $args['barcode'] ?? null,
            'group_id' => $args['group_id'] ?? null,
            'storage_location_id' => $args['storage_location_id'] ?? null,
            'amount' => $args['amount'] ?? null,
            'expires_at' => $args['expires_at'] ?? null,
        ], $user->id, 'mcp');

        return ['item' => Present::item(Present::itemQuery()->findOrFail($item->id))];
    }
}
