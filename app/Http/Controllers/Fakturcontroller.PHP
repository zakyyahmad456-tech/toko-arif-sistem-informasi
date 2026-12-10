<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFakturRequest;
use App\Models\Barang;
use App\Models\DetailFaktur;
use App\Models\Faktur;
use App\Models\Pegawai;
use App\Models\RestockPlan;
use App\Models\StokMovement;
use App\Models\Supplier;
use App\Services\StockMovementReversal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class FakturController extends Controller
{
    public function index()
    {
        $fakturs = Faktur::with('supplier', 'pegawai')
            ->latest('tanggal_faktur')
            ->paginate(10);

        return view('Faktur.Index', compact('fakturs'));
    }

    public function create(Request $request)
    {
        $suppliers = Supplier::all();
        $pegawais = Pegawai::all();
        $barangs = Barang::orderBy('nama_barang')->get();
        $restockPlan = null;
        $restockPlanItems = [];
        $supplierPrefill = null;

        if ($request->filled('restock_plan_id') || $request->filled('supplier_group')) {
            $validated = $request->validate([
                'restock_plan_id' => 'required|integer|exists:restock_plans,id',
                'supplier_group' => 'required|string|max:10',
            ]);

            $restockPlan = RestockPlan::with('items')
                ->findOrFail($validated['restock_plan_id']);
            abort_unless($restockPlan->status === 'draft', 404);

            $planItems = $restockPlan->items->filter(function ($item) use ($validated) {
                return $validated['supplier_group'] === 'unassigned'
                    ? $item->id_supplier === null
                    : $item->id_supplier === $validated['supplier_group'];
            })->values();

            abort_if($planItems->isEmpty(), 404);
            $supplierPrefill = $planItems->first()->supplier_name;
            $restockPlanItems = $planItems->map(fn ($item) => [
                'id_barang' => $item->id_barang,
                'quantity' => $item->purchase_quantity,
            ])->all();
        }

        return view('Faktur.Create', compact(
            'suppliers',
            'pegawais',
            'barangs',
            'restockPlan',
            'restockPlanItems',
            'supplierPrefill',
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
                        'keterangan' => 'Pembelian melalui faktur '.$faktur->no_faktur,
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
            'tanggal_faktur.before_or_equal' => 'Tanggal faktur tidak boleh lebih dari hari ini.',
        ]);

        DB::transaction(function () use ($validated, $faktur) {

            $faktur = Faktur::whereKey($faktur->getKey())
                ->lockForUpdate()
                ->firstOrFail();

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

    public function destroy(Faktur $faktur, StockMovementReversal $reversals)
    {
        DB::transaction(function () use ($faktur, $reversals) {
            $faktur = Faktur::whereKey($faktur->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $details = $faktur->detailFaktur()
                ->orderBy('id_barang')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($details as $detail) {
                $reversals->reversePurchase($detail);
                $detail->delete();
            }

            $faktur->delete();
        });

        return redirect()
            ->route('faktur.index')
            ->with('success', 'Faktur berhasil dibatalkan. Stok diperbarui hanya untuk detail yang memiliki movement.');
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

        if (! $supplier) {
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
        $last = Faktur::withTrashed()
            ->where('id_faktur', 'like', 'FKT%')
            ->orderByRaw(
                'CAST(SUBSTRING(id_faktur, 4) AS UNSIGNED) DESC'
            )
            ->first();

        $nextNumber = 1;

        if ($last && preg_match('/(\d+)$/', $last->id_faktur, $match)) {
            $nextNumber = (int) $match[1] + 1;
        }

        $newId = 'FKT'.str_pad(
            (string) $nextNumber,
            3,
            '0',
            STR_PAD_LEFT
        );

        while (Faktur::withTrashed()->where('id_faktur', $newId)->exists()) {
            $nextNumber++;

            $newId = 'FKT'.str_pad(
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

        $newId = 'SUP'.str_pad(
            (string) $nextNumber,
            3,
            '0',
            STR_PAD_LEFT
        );

        while (Supplier::where('id_supplier', $newId)->exists()) {
            $nextNumber++;

            $newId = 'SUP'.str_pad(
                (string) $nextNumber,
                3,
                '0',
                STR_PAD_LEFT
            );
        }

        return $newId;
    }
}
