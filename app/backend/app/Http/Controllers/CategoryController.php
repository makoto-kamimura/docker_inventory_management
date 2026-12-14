<?php

namespace App\Http\Controllers;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function index()
    {
        return Category::orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('categories', 'name')->where('tenant_id', auth()->user()->tenant_id),
            ],
        ]);

        return Category::create($data);
    }

    /** 名前の変更 (テナント内で重複しないこと。自分自身の今の名前は除く) */
    public function update(Request $request, Category $category)
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('categories', 'name')
                    ->where('tenant_id', auth()->user()->tenant_id)
                    ->ignore($category->id),
            ],
        ]);

        $category->update($data);

        return $category;
    }

    public function destroy(Category $category)
    {
        if ($category->items()->exists()) {
            return response()->json(['message' => 'このカテゴリには物品が登録されています。先に物品を移動または削除してください。'], 422);
        }
        $category->delete();
        return response()->noContent();
    }
}
