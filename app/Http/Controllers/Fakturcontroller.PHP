<?php

namespace App\Http\Controllers;

use App\Models\Faktur;
use App\Models\DetailFaktur;
use App\Models\Supplier;
use App\Models\Pegawai;
use App\Models\Barang;
use App\Models\StokMovement;
use App\Http\Requests\StoreFakturRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FakturController extends Controller
{
    public function index()
    {
        $fakturs = Faktur::with('supplier', 'pegawai')
            ->latest('tanggal_faktur')
            ->paginate(10);

        return view('Faktur.Index', compact('fakturs'));
    }

    public function create()
    {
        $suppliers = Supplier::all();
        $pegawais = Pegawai::all();
        $barangs = Barang::orderBy('nama_barang')->get();

        return view('Faktur.Create', compact(
            'suppliers',
            'pegawais',
            'barangs'
        ));
    }

    public function store(StoreFakturRequest $request)
    {
        $validated = $request->validated();

        $faktur = DB::transaction(function () use ($validated) {

            // 1. Cari atau buat supplier.
            $idSupplier = $this->resolveSupplier($validated);

            // 2. Hitung total pembelian.
            $total = 0;

            foreach ($validated['items'] as $item) {
                $total += (int) $item['quantity']
                    * (float) $item['harga_satuan'];
            }

            // 3. Simpan kepala faktur.
            $faktur = Faktur::create([
                'id_faktur' => $this->generateFakturId(),
                'no_faktur' => $validated['no_faktur'],
                'tanggal_faktur' => $validated['tanggal_faktur'],
                'id_supplier' => $idSupplier,
                'id_pegawai' => $validated['id_pegawai'] ?? null,
                'total_jumlah_faktur' => $total,
            ]);

            // 4. Simpan detail barang berdasarkan ID barang.
            foreach ($validated['items'] as $item) {

                $barang = Barang::where(
                    'id_barang',
                    $item['id_barang']
                )->lockForUpdate()->firstOrFail();

                $quantity = (int) $item['quantity'];
                $hargaBeli = (float) $item['harga_satuan'];
                $subtotal = round($quantity * $hargaBeli, 2);

                // 5. Simpan detail faktur.
                $detail = DetailFaktur::create([
                    'id_faktur' => $faktur->id_faktur,
                    'id_barang' => $barang->id_barang,
                    'quantity' => $quantity,
                    'harga_beli' => $hargaBeli,
                    'subtotal_faktur' => $subtotal,
                ]);

                // 6. Tambahkan stok jika sudah diverifikasi.
                if ($barang->stok_terverifikasi) {

                    $stokSebelum = (int) $barang->stok;
                    $stokSesudah = $stokSebelum + $quantity;

                    $barang->update([
                        'stok' => $stokSesudah,
                    ]);

                    // 7. Catat pergerakan stok.
                    StokMovement::create([
                        'id_barang' => $barang->id_barang,
                        'jenis' => 'masuk',
                        'jumlah' => $quantity,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'keterangan' => 'Pembelian melalui faktur ' . $faktur->no_faktur,
                        'referensi_tipe' => 'detail_faktur',
                        'referensi_id' => $detail->id,
                    ]);
                }
            }

            return $faktur;
        });

        return redirect()
            ->route('faktur.show', $faktur)
            ->with('success', 'Faktur pembelian berhasil disimpan.');
    }

    public function show(Faktur $faktur)
    {
        $faktur->load(
            'supplier',
            'pegawai',
            'detailFaktur.barang'
        );

        $barangs = Barang::all();

        return view('Faktur.Show', compact('faktur', 'barangs'));
    }

    public function edit(Faktur $faktur)
    {
        $faktur->load('detailFaktur.barang');

        $suppliers = Supplier::all();
        $pegawais = Pegawai::all();
        $barangs = Barang::all();

        return view('Faktur.Edit', compact(
            'faktur',
            'suppliers',
            'pegawais',
            'barangs'
        ));
    }

    // Edit faktur hanya mengubah informasi kepala faktur.
    // Detail barang diubah melalui menu Detail Faktur.
    public function update(Request $request, Faktur $faktur)
    {
        $validated = $request->validate([
            'no_faktur' => 'required|string|max:50',
            'tanggal_faktur' => 'required|date|before_or_equal:today',
            'nama_supplier' => 'nullable|string|max:100',
            'alamat_supplier' => 'nullable|string|max:255',
            'no_telp_supplier' => 'nullable|string|max:20',
            'id_pegawai' => 'nullable|exists:pegawai,id_pegawai',
        ], [
            'tanggal_faktur.before_or_equal' =>
                'Tanggal faktur tidak boleh lebih dari hari ini.',
        ]);

        DB::transaction(function () use ($validated, $faktur) {

            $idSupplier = $this->resolveSupplier($validated);

            $faktur->update([
                'no_faktur' => $validated['no_faktur'],
                'tanggal_faktur' => $validated['tanggal_faktur'],
                'id_supplier' => $idSupplier,
                'id_pegawai' => $validated['id_pegawai'] ?? null,
            ]);
        });

        return redirect()
            ->route('faktur.show', $faktur)
            ->with(
                'success',
                'Informasi faktur berhasil diperbarui. Untuk mengubah barang, gunakan menu Detail Faktur.'
            );
    }

    public function destroy(Faktur $faktur)
    {
        $fileFaktur = $faktur->file_faktur;

        DB::transaction(function () use ($faktur) {

            $detailIds = $faktur->detailFaktur()->pluck('id');

            // Cegah penghapusan jika sudah ada riwayat stok.
            $memilikiRiwayatStok = StokMovement::where(
                'referensi_tipe',
                'detail_faktur'
            )->whereIn('referensi_id', $detailIds)->exists();

            if ($memilikiRiwayatStok) {
                throw ValidationException::withMessages([
                    'faktur' =>
                        'Faktur tidak dapat dihapus karena detailnya memiliki riwayat pergerakan stok.',
                ]);
            }

            $faktur->detailFaktur()->delete();
            $faktur->delete();
        });

        if ($fileFaktur) {
            Storage::disk('public')->delete($fileFaktur);
        }

        return redirect()
            ->route('faktur.index')
            ->with('success', 'Faktur berhasil dihapus.');
    }

    public function print(Faktur $faktur)
    {
        $faktur->load(
            'supplier',
            'pegawai',
            'detailFaktur.barang'
        );

        return view('Faktur.print', compact('faktur'));
    }

    public function deleteFile(Faktur $faktur)
    {
        if ($faktur->file_faktur) {
            Storage::disk('public')->delete($faktur->file_faktur);

            $faktur->update([
                'file_faktur' => null,
            ]);
        }

        return redirect()
            ->route('faktur.show', $faktur)
            ->with('success', 'File faktur berhasil dihapus.');
    }

    public function upload(Request $request, Faktur $faktur)
    {
        $request->validate([
            'file_faktur' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $path = $request->file('file_faktur')
            ->store('faktur', 'public');

        if ($faktur->file_faktur) {
            Storage::disk('public')->delete($faktur->file_faktur);
        }

        $faktur->update([
            'file_faktur' => $path,
        ]);

        return redirect()
            ->route('faktur.show', $faktur)
            ->with('success', 'File faktur berhasil diupload.');
    }

    private function resolveSupplier(array $data): ?string
    {
        $namaSupplier = trim($data['nama_supplier'] ?? '');

        if ($namaSupplier === '') {
            return null;
        }

        $supplier = Supplier::where(
            'nama_supplier',
            $namaSupplier
        )->first();

        if (!$supplier) {
            $supplier = Supplier::create([
                'id_supplier' => $this->generateSupplierId(),
                'nama_supplier' => $namaSupplier,
                'alamat_supplier' => $data['alamat_supplier'] ?? null,
                'no_telp_supplier' => $data['no_telp_supplier'] ?? null,
            ]);
        }

        return $supplier->id_supplier;
    }

    private function generateFakturId(): string
    {
        $last = Faktur::where('id_faktur', 'like', 'FKT%')
            ->orderByRaw(
                'CAST(SUBSTRING(id_faktur, 4) AS UNSIGNED) DESC'
            )
            ->first();

        $nextNumber = 1;

        if ($last && preg_match('/(\d+)$/', $last->id_faktur, $match)) {
            $nextNumber = (int) $match[1] + 1;
        }

        $newId = 'FKT' . str_pad(
            (string) $nextNumber,
            3,
            '0',
            STR_PAD_LEFT
        );

        while (Faktur::where('id_faktur', $newId)->exists()) {
            $nextNumber++;

            $newId = 'FKT' . str_pad(
                (string) $nextNumber,
                3,
                '0',
                STR_PAD_LEFT
            );
        }

        return $newId;
    }

    private function generateSupplierId(): string
    {
        $last = Supplier::where('id_supplier', 'like', 'SUP%')
            ->orderByRaw(
                'CAST(SUBSTRING(id_supplier, 4) AS UNSIGNED) DESC'
            )
            ->first();

        $nextNumber = 1;

        if ($last && preg_match('/(\d+)$/', $last->id_supplier, $match)) {
            $nextNumber = (int) $match[1] + 1;
        }

        $newId = 'SUP' . str_pad(
            (string) $nextNumber,
            3,
            '0',
            STR_PAD_LEFT
        );

        while (Supplier::where('id_supplier', $newId)->exists()) {
            $nextNumber++;

            $newId = 'SUP' . str_pad(
                (string) $nextNumber,
                3,
                '0',
                STR_PAD_LEFT
            );
        }

        return $newId;
    }
}
