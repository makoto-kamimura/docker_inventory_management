<?php

namespace App\Http\Controllers;

use App\Models\StorageLocation;
use Illuminate\Http\Request;

class StorageLocationController extends Controller
{
    public function index()
    {
        return StorageLocation::orderBy('description')->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'description' => 'required|string|max:2000',
        ]);

        return StorageLocation::create($data);
    }

    /** 説明 (画面では保管場所の名前) の変更 */
    public function update(Request $request, StorageLocation $storageLocation)
    {
        $data = $request->validate([
            'description' => 'required|string|max:2000',
        ]);

        $storageLocation->update($data);

        return $storageLocation;
    }

    public function destroy(StorageLocation $storageLocation)
    {
        $storageLocation->delete();
        return response()->noContent();
    }
}
