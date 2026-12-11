<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StokController extends Controller
{
    // Menampilkan daftar stok barang
    public function index()
    {
        $barangs = Barang::orderBy('nama_barang')
            ->paginate(10);

        return view('stok.index', compact('barangs'));
    }

    // Batas minimum dapat dikelola tanpa mengubah stok saat ini.
    public function update(Request $request, string $id_barang)
    {
        $validated = $request->validate([
            'stok_minimum' => 'required|integer|min:0|max:2147483647',
        ]);

        DB::transaction(function () use ($validated, $id_barang) {
            $barang = Barang::where('id_barang', $id_barang)
                ->lockForUpdate()
                ->firstOrFail();

            $barang->update([
                'stok_minimum' => $validated['stok_minimum'],
            ]);
        });

        return redirect()
            ->route('stok.index')
            ->with('success', 'Batas minimum stok berhasil diperbarui. Gunakan Stock Opname untuk mengubah stok.');
    }
}
