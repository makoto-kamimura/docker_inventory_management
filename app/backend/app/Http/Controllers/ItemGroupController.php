<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class ItemGroupController extends Controller
{
    public function index()
    {
        return ItemGroup::withCount('items')->orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('item_groups', 'name')->where('tenant_id', auth()->user()->tenant_id),
            ],
        ]);

        return ItemGroup::create($data);
    }

    /** 名前の変更 (テナント内で重複しないこと。自分自身の今の名前は除く) */
    public function update(Request $request, ItemGroup $itemGroup)
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('item_groups', 'name')
                    ->where('tenant_id', auth()->user()->tenant_id)
                    ->ignore($itemGroup->id),
            ],
        ]);

        $itemGroup->update($data);

        return $itemGroup->loadCount('items');
    }

    public function destroy(ItemGroup $itemGroup)
    {
        // group_id は nullOnDelete で自動 null 化されるため物品は残る
        $itemGroup->delete();
        return response()->noContent();
    }

    public function updateItemGroup(Request $request, Item $item)
    {
        $data = $request->validate([
            'group_id' => [
                'nullable', 'integer',
                Rule::exists('item_groups', 'id')->where('tenant_id', auth()->user()->tenant_id),
            ],
        ]);

        $item->update(['group_id' => $data['group_id']]);
        return $item->load(['category', 'group']);
    }
}
