<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BarangController extends Controller
{
    public function index()
    {
        $barangs = Barang::paginate(8);

        return view('Barang.Index', compact('barangs'));
    }

    public function create()
    {
        return view('Barang.Create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'id_barang' => 'required|string|max:10|unique:barang,id_barang',
            'nama_barang' => 'required|string|max:100',
            'harga' => 'required|numeric|min:0',
            'disc' => 'sometimes|numeric|min:0|max:999.99',
            'satuan' => 'nullable|string|max:20',
            'stok_minimum' => 'sometimes|integer|min:0',
        ]);

        Barang::create($validated);

        return redirect()->route('barang.index')->with('success', 'Barang berhasil ditambahkan.');
    }

    public function show(Barang $barang)
    {
        return view('Barang.Show', compact('barang'));
    }

    public function edit(Barang $barang)
    {
        return view('Barang.Edit', compact('barang'));
    }

    public function update(Request $request, Barang $barang)
    {
        $validated = $request->validate([
            'nama_barang' => 'required|string|max:100',
            'harga' => 'required|numeric|min:0',
            'disc' => 'sometimes|numeric|min:0|max:999.99',
            'satuan' => 'nullable|string|max:20',
            'stok_minimum' => 'sometimes|integer|min:0',
        ]);

        $barang->update($validated);

        return redirect()->route('barang.index')->with('success', 'Barang berhasil diperbarui.');
    }

    public function destroy(Barang $barang)
    {
        $hasHistory = DB::transaction(function () use ($barang) {
            $barang = Barang::whereKey($barang->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $barang->detailNota()->withTrashed()->exists()
                || $barang->detailFaktur()->withTrashed()->exists()
                || $barang->stokMovements()->exists()
                || $barang->stockOpnameItems()->exists()
            ) {
                return true;
            }

            $barang->delete();

            return false;
        });

        if ($hasHistory) {
            return back()->with('error', 'Barang tidak dapat dihapus karena masih memiliki riwayat transaksi, pergerakan stok, atau Stock Opname.');
        }

        return redirect()->route('barang.index')->with('success', 'Barang berhasil dihapus.');
    }
}
