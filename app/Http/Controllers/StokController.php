<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\StokMovement;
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

    // Menyimpan hasil penghitungan stok fisik
    public function update(Request $request, string $id_barang)
    {
        $request->validate([
            'stok' => 'required|integer|min:0',
            'stok_minimum' => 'required|integer|min:0',
        ]);

        DB::transaction(function () use ($request, $id_barang) {

            $barang = Barang::where('id_barang', $id_barang)
                ->lockForUpdate()
                ->firstOrFail();

            $stokSebelum = $barang->stok;
            $stokSesudah = $request->stok;

            $jumlahPerubahan = abs($stokSesudah - $stokSebelum);

            $keterangan = $barang->stok_terverifikasi
                ? 'Penyesuaian stok berdasarkan penghitungan fisik.'
                : 'Verifikasi stok awal berdasarkan penghitungan fisik.';

            $barang->update([
                'stok' => $stokSesudah,
                'stok_minimum' => $request->stok_minimum,
                'stok_terverifikasi' => true,
            ]);

            StokMovement::create([
                'id_barang' => $barang->id_barang,
                'jenis' => 'penyesuaian',
                'jumlah' => $jumlahPerubahan,
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $stokSesudah,
                'keterangan' => $keterangan,
            ]);
        });

        return redirect()
            ->route('stok.index')
            ->with('success', 'Stok barang berhasil diperbarui.');
    }
}