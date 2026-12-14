<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Karyawan;
use Illuminate\Http\Request;

class KaryawanController extends Controller
{
    public function index()
    {
        return response()->json(Karyawan::all());
    }

    public function store(Request $request)
    {
        $data = Karyawan::create($request->all());

        return response()->json([
            'message' => 'Data berhasil ditambah',
            'data' => $data
        ]);
    }

    public function show(string $id)
    {
        return response()->json(
            Karyawan::findOrFail($id)
        );
    }

    public function update(Request $request, string $id)
    {
        $data = Karyawan::findOrFail($id);

        $data->update($request->all());

        return response()->json([
            'message' => 'Data berhasil diubah'
        ]);
    }

    public function destroy(string $id)
    {
        Karyawan::destroy($id);

        return response()->json([
            'message' => 'Data berhasil dihapus'
        ]);
    }
}