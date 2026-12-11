<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\StokMovement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StockOpnameController extends Controller
{
    public function index(): View
    {
        $opnames = StockOpname::query()
            ->with(['creator', 'confirmer'])
            ->withCount('items')
            ->latest()
            ->paginate(15);

        return view('stock-opname.index', compact('opnames'));
    }

    public function store(): RedirectResponse
    {
        $opname = DB::transaction(function () {
            $barangs = Barang::query()
                ->orderBy('id_barang')
                ->lockForUpdate()
                ->get();

            abort_if($barangs->isEmpty(), 409, 'Tidak ada barang untuk dibuatkan sesi Stock Opname.');

            $opname = StockOpname::create([
                'created_by' => Auth::id(),
                'status' => 'draft',
            ]);

            $opnameItems = [];
            foreach ($barangs as $barang) {
                $opnameItems[] = [
                    'id_barang' => (string) $barang->getKey(),
                    'stok_sistem' => (int) $barang->getAttribute('stok'),
                ];
            }
            $opname->items()->createMany($opnameItems);

            return $opname;
        });

        return redirect()
            ->route('stock-opname.show', $opname)
            ->with('success', 'Sesi Stock Opname dibuat. Stok belum berubah.');
    }

    public function show(StockOpname $stockOpname): View
    {
        $stockOpname->load([
            'creator',
            'confirmer',
            'items' => fn ($query) => $query->with('barang')->orderBy('id_barang'),
        ]);
        $allPhysicalEntered = $stockOpname->items->isNotEmpty()
            && $stockOpname->items->every(fn (StockOpnameItem $item): bool => $item->stok_fisik !== null);

        return view('stock-opname.show', compact('stockOpname', 'allPhysicalEntered'));
    }

    public function update(Request $request, StockOpname $stockOpname): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'distinct:strict'],
            'items.*.stok_fisik' => ['required', 'integer', 'min:0', 'max:2147483647'],
        ], [
            'items.required' => 'Masukkan stok fisik seluruh barang sebelum menyimpan hasil.',
            'items.*.stok_fisik.required' => 'Stok fisik wajib diisi untuk setiap barang.',
            'items.*.stok_fisik.integer' => 'Stok fisik harus berupa bilangan bulat.',
            'items.*.stok_fisik.min' => 'Stok fisik tidak boleh kurang dari nol.',
        ]);

        DB::transaction(function () use ($validated, $stockOpname): void {
            $opname = StockOpname::query()
                ->whereKey($stockOpname->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($opname->status === 'draft', 409, 'Sesi yang sudah dikonfirmasi tidak dapat diubah.');

            $items = $opname->items()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $submitted = collect($validated['items'])
                ->keyBy(fn (array $item): int => (int) $item['id']);

            if ($items->count() !== $submitted->count() || $items->keys()->map(fn ($id): int => (int) $id)->diff($submitted->keys())->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Daftar barang sesi berubah. Muat ulang halaman sebelum menyimpan.',
                ]);
            }

            foreach ($items as $itemId => $item) {
                $item->update([
                    'stok_fisik' => (int) $submitted->get((int) $itemId)['stok_fisik'],
                ]);
            }
        });

        return redirect()
            ->route('stock-opname.show', $stockOpname)
            ->with('success', 'Stok fisik tersimpan untuk ditinjau. Stok persediaan belum berubah.');
    }

    public function confirm(StockOpname $stockOpname): RedirectResponse
    {
        DB::transaction(function () use ($stockOpname): void {
            $opname = StockOpname::query()
                ->whereKey($stockOpname->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($opname->status === 'draft', 409, 'Sesi Stock Opname ini sudah dikonfirmasi.');

            $items = $opname->items()
                ->orderBy('id_barang')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_barang');

            if ($items->isEmpty() || $items->contains(fn (StockOpnameItem $item): bool => $item->stok_fisik === null)) {
                throw ValidationException::withMessages([
                    'items' => 'Simpan dan tinjau stok fisik seluruh barang sebelum konfirmasi.',
                ]);
            }

            $barangs = Barang::query()
                ->orderBy('id_barang')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_barang');

            if ($barangs->count() !== $items->count() || $barangs->keys()->diff($items->keys())->isNotEmpty()) {
                abort(409, 'Daftar barang berubah sejak sesi dibuat. Buat sesi Stock Opname baru.');
            }

            foreach ($barangs as $idBarang => $barang) {
                if ((int) $barang->getAttribute('stok') !== (int) $items->get($idBarang)->stok_sistem) {
                    abort(409, 'Stok sistem berubah sejak sesi dibuat. Buat sesi Stock Opname baru sebelum mengonfirmasi.');
                }
            }

            foreach ($barangs as $idBarang => $barang) {
                $item = $items->get($idBarang);
                $stokSebelum = (int) $barang->getAttribute('stok');
                $stokSesudah = (int) $item->stok_fisik;
                $selisih = $stokSesudah - $stokSebelum;

                $barang->update([
                    'stok' => $stokSesudah,
                    'stok_terverifikasi' => true,
                ]);
                $item->update([
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'selisih' => $selisih,
                ]);

                if ($selisih !== 0) {
                    StokMovement::create([
                        'id_barang' => (string) $barang->getKey(),
                        'jenis' => 'penyesuaian',
                        'jumlah' => abs($selisih),
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'keterangan' => 'Penyesuaian hasil Stock Opname #'.$opname->getKey().'.',
                        'referensi_tipe' => 'stock_opname_item',
                        'referensi_id' => $item->getKey(),
                    ]);
                }
            }

            $opname->update([
                'status' => 'confirmed',
                'confirmed_by' => Auth::id(),
                'confirmed_at' => now(),
            ]);
        }, 3);

        return redirect()
            ->route('stock-opname.show', $stockOpname)
            ->with('success', 'Stock Opname dikonfirmasi dan penyesuaian stok berhasil dicatat.');
    }
}
