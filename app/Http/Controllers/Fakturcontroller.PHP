<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFakturRequest;
use App\Models\Barang;
use App\Models\DetailFaktur;
use App\Models\Faktur;
use App\Models\Pegawai;
use App\Models\RestockPlan;
use App\Models\RestockPlanItem;
use App\Models\StokMovement;
use App\Models\Supplier;
use App\Services\StockMovementReversal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

            $restockPlan = RestockPlan::findOrFail($validated['restock_plan_id']);
            abort_unless(in_array($restockPlan->status, ['draft', 'in_progress'], true), 404);

            $planItems = $restockPlan->items()
                ->whereDoesntHave('purchaseDetails', function ($query) {
                    $query->whereHas('faktur', fn ($fakturQuery) => $fakturQuery->whereIn('status', ['draft', 'confirmed']));
                })
                ->get()
                ->filter(function ($item) use ($validated) {
                    return $validated['supplier_group'] === 'unassigned'
                        ? $item->id_supplier === null
                        : $item->id_supplier === $validated['supplier_group'];
                })->values();

            if ($request->boolean('items_selected')) {
                $selectedIds = $request->validate([
                    'items' => ['required', 'array', 'min:1'],
                    'items.*' => ['required', 'integer', 'distinct', 'exists:restock_plan_items,id'],
                ])['items'];
                abort_if(
                    collect($selectedIds)->diff($planItems->pluck('id'))->isNotEmpty(),
                    422,
                    'Produk pilihan tidak termasuk grup supplier pada rencana ini.',
                );
                $planItems = $planItems->whereIn('id', $selectedIds)->values();
            }

            abort_if($planItems->isEmpty(), 404);
            $supplierPrefill = $planItems->first()->supplier_name;
            $restockPlanItems = $planItems->map(fn ($item) => [
                'id' => $item->id,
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
            $plan = null;
            $planItems = collect();
            $planItemIds = collect($validated['items'])
                ->pluck('restock_plan_item_id')
                ->filter()
                ->map(fn ($id) => (int) $id);

            if (! empty($validated['restock_plan_id'])) {
                $plan = RestockPlan::whereKey($validated['restock_plan_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! in_array($plan->status, ['draft', 'in_progress'], true)) {
                    throw ValidationException::withMessages([
                        'restock_plan_id' => 'Rencana restock ini tidak lagi dapat digunakan.',
                    ]);
                }

                if ($planItemIds->isEmpty()) {
                    throw ValidationException::withMessages([
                        'items' => 'Pilih minimal satu rekomendasi restock untuk membuat faktur.',
                    ]);
                }

                if ($planItemIds->count() !== $planItemIds->unique()->count()) {
                    throw ValidationException::withMessages([
                        'items' => 'Produk rekomendasi duplikat tidak dapat dimasukkan.',
                    ]);
                }

                $planItems = RestockPlanItem::where('restock_plan_id', $plan->getKey())
                    ->whereIn('id', $planItemIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($planItems->count() !== $planItemIds->count()) {
                    throw ValidationException::withMessages([
                        'items' => 'Satu atau lebih rekomendasi tidak termasuk rencana restock ini.',
                    ]);
                }

                foreach ($planItems as $planItem) {
                    $alreadyPurchased = $planItem->purchaseDetails()
                        ->whereHas('faktur', fn ($query) => $query->whereIn('status', ['draft', 'confirmed']))
                        ->exists();
                    if ($alreadyPurchased) {
                        throw ValidationException::withMessages([
                            'items' => 'Produk rekomendasi sudah memiliki pembelian aktif.',
                        ]);
                    }
                }
            } elseif ($planItemIds->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'restock_plan_id' => 'Rencana restock wajib dipilih untuk menghubungkan rekomendasi.',
                ]);
            }

            foreach ($validated['items'] as $item) {
                if (empty($item['restock_plan_item_id'])) {
                    continue;
                }
                $planItem = $planItems->get((int) $item['restock_plan_item_id']);
                if (! $planItem || $planItem->id_barang !== $item['id_barang']) {
                    throw ValidationException::withMessages([
                        'items' => 'Produk pada faktur tidak cocok dengan rekomendasi restock.',
                    ]);
                }
            }

            $idSupplier = $this->resolveSupplier($validated);

            $faktur = Faktur::create([
                'id_faktur' => $this->generateFakturId(),
                'no_faktur' => $validated['no_faktur'],
                'tanggal_faktur' => $validated['tanggal_faktur'],
                'id_supplier' => $idSupplier,
                'id_pegawai' => $validated['id_pegawai'] ?? null,
                'total_jumlah_faktur' => 0,
                'status' => 'draft',
                'restock_plan_id' => $plan?->getKey(),
            ]);

            $productIds = collect($validated['items'])
                ->pluck('id_barang')
                ->unique()
                ->sort()
                ->values();
            $products = Barang::whereIn('id_barang', $productIds)
                ->orderBy('id_barang')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_barang');
            if ($products->count() !== $productIds->count()) {
                throw ValidationException::withMessages([
                    'items' => 'Satu atau lebih barang sudah tidak tersedia.',
                ]);
            }

            foreach ($validated['items'] as $item) {
                $quantity = (int) $item['quantity'];
                $hargaBeli = round((float) $item['harga_satuan'], 2);
                $subtotal = round($quantity * $hargaBeli, 2);

                DetailFaktur::create([
                    'id_faktur' => $faktur->id_faktur,
                    'id_barang' => $item['id_barang'],
                    'quantity' => $quantity,
                    'harga_beli' => $hargaBeli,
                    'subtotal_faktur' => $subtotal,
                    'restock_plan_item_id' => $item['restock_plan_item_id'] ?? null,
                ]);
                if (isset($item['restock_plan_item_id'])) {
                    $planItems->get((int) $item['restock_plan_item_id'])->update([
                        'purchase_quantity' => $quantity,
                    ]);
                }
            }

            $faktur->total_jumlah_faktur = $faktur->detailFaktur()->sum('subtotal_faktur');
            $faktur->save();

            if ($plan) {
                $this->syncRestockPlanStatus($plan);
            }

            return $faktur;
        });

        return redirect()
            ->route('faktur.show', $faktur)
            ->with('success', 'Draft faktur pembelian berhasil disimpan. Stok belum berubah.');
    }

    public function confirm(Faktur $faktur)
    {
        DB::transaction(function () use ($faktur) {
            $lockedFaktur = Faktur::whereKey($faktur->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedFaktur->status !== 'draft') {
                throw ValidationException::withMessages([
                    'faktur' => 'Hanya draft faktur yang dapat dikonfirmasi.',
                ]);
            }

            $plan = $lockedFaktur->restock_plan_id
                ? RestockPlan::whereKey($lockedFaktur->restock_plan_id)->lockForUpdate()->firstOrFail()
                : null;
            $details = $lockedFaktur->detailFaktur()
                ->orderBy('id_barang')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if ($details->isEmpty()) {
                throw ValidationException::withMessages([
                    'faktur' => 'Faktur tanpa detail barang tidak dapat dikonfirmasi.',
                ]);
            }

            $products = Barang::whereIn('id_barang', $details->pluck('id_barang')->unique())
                ->orderBy('id_barang')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_barang');

            foreach ($details as $detail) {
                $barang = $products->get($detail->id_barang);
                if (! $barang || ! $barang->stok_terverifikasi) {
                    throw ValidationException::withMessages([
                        'stok' => 'Stok setiap barang harus diverifikasi sebelum faktur dikonfirmasi.',
                    ]);
                }

                if (StokMovement::where('referensi_tipe', 'detail_faktur')
                    ->where('referensi_id', $detail->getKey())
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'faktur' => 'Movement stok untuk detail faktur ini sudah tercatat.',
                    ]);
                }
            }

            foreach ($details as $detail) {
                $barang = $products->get($detail->id_barang);
                $stockBefore = (int) $barang->stok;
                $quantity = (int) $detail->quantity;
                $stockAfter = $stockBefore + $quantity;
                if ($stockAfter > 2147483647) {
                    throw ValidationException::withMessages([
                        'stok' => 'Jumlah stok melebihi kapasitas penyimpanan.',
                    ]);
                }

                $barang->update(['stok' => $stockAfter]);
                StokMovement::create([
                    'id_barang' => $barang->id_barang,
                    'jenis' => 'masuk',
                    'jumlah' => $quantity,
                    'stok_sebelum' => $stockBefore,
                    'stok_sesudah' => $stockAfter,
                    'keterangan' => 'Pembelian melalui faktur '.$lockedFaktur->no_faktur,
                    'referensi_tipe' => 'detail_faktur',
                    'referensi_id' => $detail->getKey(),
                ]);
            }

            $lockedFaktur->update([
                'status' => 'confirmed',
                'confirmed_at' => now(),
            ]);

            if ($plan) {
                $this->syncRestockPlanStatus($plan);
            }
        });

        return redirect()
            ->route('faktur.show', $faktur)
            ->with('success', 'Faktur dikonfirmasi. Stok dan histori movement berhasil diperbarui.');
    }

    public function show(Faktur $faktur)
    {
        $faktur->load(
            'supplier',
            'pegawai',
            'detailFaktur.barang',
            'restockPlan'
        );

        $barangs = Barang::all();

        return view('Faktur.Show', compact('faktur', 'barangs'));
    }

    public function edit(Faktur $faktur)
    {
        abort_unless($faktur->status === 'draft', 404);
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
            abort_unless($faktur->status === 'draft', 409, 'Hanya draft faktur yang dapat diubah.');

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
            $plan = $faktur->restock_plan_id
                ? RestockPlan::whereKey($faktur->restock_plan_id)->lockForUpdate()->firstOrFail()
                : null;

            $details = $faktur->detailFaktur()
                ->orderBy('id_barang')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($faktur->status === 'confirmed') {
                foreach ($details as $detail) {
                    $reversals->reversePurchase($detail);
                }
            } else {
                foreach ($details as $detail) {
                    if (StokMovement::where('referensi_tipe', 'detail_faktur')
                        ->where('referensi_id', $detail->getKey())
                        ->exists()) {
                        throw ValidationException::withMessages([
                            'faktur' => 'Draft faktur memiliki movement stok yang tidak semestinya. Pembatalan ditolak.',
                        ]);
                    }
                }
            }

            foreach ($details as $detail) {
                $detail->delete();
            }

            $faktur->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
            ]);
            $faktur->delete();

            if ($plan) {
                $this->syncRestockPlanStatus($plan);
            }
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
            Storage::disk('local')->delete($faktur->file_faktur);
            Storage::disk('public')->delete($faktur->file_faktur);

            $faktur->update([
                'file_faktur' => null,
            ]);
        }

        return redirect()
            ->route('faktur.show', $faktur)
            ->with('success', 'File faktur berhasil dihapus.');
    }

    public function file(Faktur $faktur)
    {
        $disk = $this->fileDisk($faktur);
        $storage = Storage::disk($disk);
        $path = $faktur->file_faktur;
        $mimeType = $storage->mimeType($path);
        $contentType = in_array($mimeType, ['application/pdf', 'image/jpeg', 'image/png'], true)
            ? $mimeType
            : 'application/octet-stream';

        return response()->file($storage->path($path), [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadFile(Faktur $faktur)
    {
        $disk = $this->fileDisk($faktur);
        $path = $faktur->file_faktur;

        return Storage::disk($disk)->download($path, basename($path), [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function legacyFile(string $path)
    {
        $faktur = Faktur::where('file_faktur', 'faktur/'.$path)->firstOrFail();

        return $this->file($faktur);
    }

    private function fileDisk(Faktur $faktur): string
    {
        abort_unless($faktur->file_faktur, 404);

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($faktur->file_faktur)) {
                return $disk;
            }
        }

        abort(404);
    }

    public function upload(Request $request, Faktur $faktur)
    {
        $request->validate([
            'file_faktur' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $path = $request->file('file_faktur')
            ->store('faktur', 'local');

        if ($faktur->file_faktur && Storage::disk('local')->exists($faktur->file_faktur)) {
            Storage::disk('local')->delete($faktur->file_faktur);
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

    private function syncRestockPlanStatus(RestockPlan $plan): void
    {
        if ($plan->status === 'cancelled') {
            return;
        }

        $hasActivePurchase = $plan->fakturs()
            ->whereIn('status', ['draft', 'confirmed'])
            ->exists();
        if (! $hasActivePurchase) {
            $plan->update(['status' => 'draft']);

            return;
        }

        $hasUnconfirmedItems = $plan->items()
            ->whereDoesntHave('purchaseDetails', function ($query) {
                $query->whereHas('faktur', fn ($fakturQuery) => $fakturQuery->where('status', 'confirmed'));
            })
            ->exists();

        $plan->update(['status' => $hasUnconfirmedItems ? 'in_progress' : 'completed']);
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
