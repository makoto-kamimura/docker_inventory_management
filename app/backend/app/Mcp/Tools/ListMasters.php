<?php

namespace App\Mcp\Tools;

use App\Mcp\Tool;
use App\Models\Category;
use App\Models\ItemGroup;
use App\Models\StorageLocation;
use App\Models\User;

class ListMasters extends Tool
{
    public function name(): string
    {
        return 'list_masters';
    }

    public function title(): string
    {
        return 'カテゴリ・グループ・保管場所';
    }

    public function description(): string
    {
        return '品目の分類に使うカテゴリ・グループ・保管場所の一覧を返す。品目を作るときのカテゴリの ID を調べるのに使う。'.self::UNTRUSTED;
    }

    protected function properties(): array
    {
        return [];
    }

    public function outputSchema(): array
    {
        return self::obj([
            'categories' => self::listOf(self::obj(['id' => self::INT, 'name' => self::STR, 'items_count' => self::INT])),
            'groups' => self::listOf(self::obj(['id' => self::INT, 'name' => self::STR])),
            'storage_locations' => self::listOf(self::obj(['id' => self::INT, 'description' => self::STR])),
        ]);
    }

    public function handle(array $args, User $user): array
    {
        return [
            'categories' => Category::withCount('items')->orderBy('name')->get()
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name, 'items_count' => (int) $c->items_count])->all(),
            'groups' => ItemGroup::orderBy('name')->get()->map(fn (ItemGroup $g) => ['id' => $g->id, 'name' => $g->name])->all(),
            'storage_locations' => StorageLocation::orderBy('description')->get()
                ->map(fn (StorageLocation $s) => ['id' => $s->id, 'description' => self::clip($s->description)[0]])->all(),
        ];
    }
}
