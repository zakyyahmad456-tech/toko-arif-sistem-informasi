<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\RestockPlan;
use App\Models\RestockPlanItem;
use App\Services\InventorySalesHistory;
use App\Services\PurchaseHistoryLookup;
use App\Services\RestockRecommendationCalculator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RestockPlanController extends Controller
{
    private const PERIOD_OPTIONS = [
        '7_hari' => '7 hari terakhir',
        '30_hari' => '30 hari terakhir',
        '90_hari' => '90 hari terakhir',
        'bulan_ini' => 'Bulan ini',
        'tahun_ini' => 'Tahun ini',
    ];

    public function index()
    {
        $plans = RestockPlan::query()
            ->with('creator')
            ->withCount('items')
            ->with('items:id,restock_plan_id,purchase_quantity,harga_beli_estimasi')
            ->latest()
            ->paginate(15);

        foreach ($plans as $plan) {
            $plan->setAttribute('estimasi_biaya', $this->costSummary($plan->items));
        }

        return view('restock-plans.index', compact('plans'));
    }

    public function create(
        Request $request,
        InventorySalesHistory $salesHistory,
        RestockRecommendationCalculator $calculator,
        PurchaseHistoryLookup $purchaseHistory,
    ) {
        $validated = $request->validate([
            'periode' => ['nullable', 'string', Rule::in(array_keys(self::PERIOD_OPTIONS))],
        ]);
        $periode = $validated['periode'] ?? '30_hari';
        $analysis = $this->buildCandidates($periode, $salesHistory, $calculator, $purchaseHistory);

        return view('restock-plans.create', [
            'periode' => $periode,
            'periodeOptions' => self::PERIOD_OPTIONS,
            'tanggalMulai' => $analysis['tanggal_mulai']->copy()->locale('id')->translatedFormat('d F Y'),
            'tanggalSelesai' => $analysis['tanggal_selesai']->copy()->locale('id')->translatedFormat('d F Y'),
            'jumlahHari' => $analysis['jumlah_hari'],
            'candidates' => collect($analysis['candidates'])->values(),
        ]);
    }

    public function store(
        Request $request,
        InventorySalesHistory $salesHistory,
        RestockRecommendationCalculator $calculator,
        PurchaseHistoryLookup $purchaseHistory,
    ) {
        $validated = $request->validate([
            'periode_analisis' => ['required', 'string', Rule::in(array_keys(self::PERIOD_OPTIONS))],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id_barang' => ['required', 'string', 'distinct:strict', 'exists:barang,id_barang'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
        ], [
            'items.required' => 'Pilih minimal satu produk untuk rencana restock.',
            'items.min' => 'Pilih minimal satu produk untuk rencana restock.',
            'items.*.id_barang.distinct' => 'Produk duplikat tidak dapat dimasukkan dalam satu rencana.',
            'items.*.quantity.integer' => 'Jumlah pembelian harus berupa bilangan bulat.',
            'items.*.quantity.min' => 'Jumlah pembelian minimal satu unit.',
        ]);

        $plan = DB::transaction(function () use ($validated, $salesHistory, $calculator, $purchaseHistory) {
            $productIds = collect($validated['items'])->pluck('id_barang')->all();
            sort($productIds, SORT_STRING);

            $lockedProducts = Barang::query()
                ->whereIn('id_barang', $productIds)
                ->orderBy('id_barang')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_barang');

            if ($lockedProducts->count() !== count($productIds)) {
                throw ValidationException::withMessages([
                    'items' => 'Satu atau lebih produk sudah tidak tersedia.',
                ]);
            }

            if ($lockedProducts->contains(fn (Barang $barang) => ! (bool) $barang->stok_terverifikasi)) {
                throw ValidationException::withMessages([
                    'items' => 'Produk dengan stok belum diverifikasi tidak dapat direncanakan untuk pembelian.',
                ]);
            }

            $analysis = $this->buildCandidates(
                $validated['periode_analisis'],
                $salesHistory,
                $calculator,
                $purchaseHistory,
                $productIds,
            );

            foreach ($productIds as $productId) {
                if (! isset($analysis['candidates'][$productId])) {
                    throw ValidationException::withMessages([
                        'items' => 'Rekomendasi produk sudah berubah. Muat ulang halaman sebelum menyimpan.',
                    ]);
                }
            }

            $plan = RestockPlan::create([
                'created_by' => Auth::id(),
                'status' => 'draft',
                'periode_analisis' => $validated['periode_analisis'],
                'tanggal_mulai' => $analysis['tanggal_mulai']->toDateString(),
                'tanggal_selesai' => $analysis['tanggal_selesai']->toDateString(),
            ]);

            $quantities = collect($validated['items'])->keyBy('id_barang');
            foreach ($productIds as $productId) {
                $candidate = $analysis['candidates'][$productId];
                $purchase = $quantities->get($productId);

                $plan->items()->create([
                    'id_barang' => $productId,
                    'recommended_quantity' => $candidate['recommended_quantity'],
                    'purchase_quantity' => (int) $purchase['quantity'],
                    'id_supplier' => $candidate['id_supplier'],
                    'supplier_name' => $candidate['supplier_name'],
                    'harga_beli_estimasi' => $candidate['harga_beli'],
                    'source_faktur_id' => $candidate['source_faktur_id'],
                    'tanggal_sumber_harga' => $candidate['tanggal_sumber_harga'],
                ]);
            }

            return $plan;
        });

        return redirect()
            ->route('restock-plans.show', $plan)
            ->with('success', 'Draft rencana restock berhasil disimpan. Stok belum berubah.');
    }

    public function show(RestockPlan $restockPlan)
    {
        $restockPlan->load(['creator', 'items.barang']);
        $eligiblePlanItemIds = $restockPlan->items()
            ->whereDoesntHave('purchaseDetails', function ($query) {
                $query->whereHas('faktur', fn ($fakturQuery) => $fakturQuery->whereIn('status', ['draft', 'confirmed']));
            })
            ->pluck('id')
            ->all();
        $purchaseHistory = $restockPlan->fakturs()
            ->withTrashed()
            ->with([
                'supplier',
                'detailFaktur' => fn ($query) => $query->withTrashed()->with('barang'),
            ])
            ->latest()
            ->get();

        return view('restock-plans.show', [
            'plan' => $restockPlan,
            'costSummary' => $this->costSummary($restockPlan->items),
            'purchaseHistory' => $purchaseHistory,
            'eligiblePlanItemIds' => $eligiblePlanItemIds,
        ]);
    }

    public function edit(RestockPlan $restockPlan)
    {
        abort_unless($restockPlan->status === 'draft', 404);
        $restockPlan->load(['items.barang']);

        return view('restock-plans.edit', ['plan' => $restockPlan]);
    }

    public function update(Request $request, RestockPlan $restockPlan)
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'distinct:strict', 'exists:restock_plan_items,id'],
            'items.*.purchase_quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
        ], [
            'items.*.purchase_quantity.integer' => 'Jumlah pembelian harus berupa bilangan bulat.',
            'items.*.purchase_quantity.min' => 'Jumlah pembelian minimal satu unit.',
        ]);

        DB::transaction(function () use ($validated, $restockPlan) {
            $plan = RestockPlan::query()
                ->whereKey($restockPlan->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($plan->status === 'draft', 409, 'Hanya draft yang dapat diubah.');

            $items = $plan->items()->lockForUpdate()->get()->keyBy('id');
            $submittedIds = collect($validated['items'])->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
            $existingIds = $items->keys()->map(fn ($id) => (int) $id)->sort()->values();

            if ($submittedIds->all() !== $existingIds->all()) {
                throw ValidationException::withMessages([
                    'items' => 'Daftar produk draft tidak dapat ditambah atau dihapus dari formulir perubahan.',
                ]);
            }

            $productIds = $items->pluck('id_barang')->all();
            $products = Barang::query()
                ->whereIn('id_barang', $productIds)
                ->orderBy('id_barang')
                ->lockForUpdate()
                ->get();

            if ($products->contains(fn (Barang $barang) => ! (bool) $barang->stok_terverifikasi)) {
                throw ValidationException::withMessages([
                    'items' => 'Draft tidak dapat diubah karena stok salah satu produk belum diverifikasi.',
                ]);
            }

            $submitted = collect($validated['items'])->keyBy(fn ($item) => (int) $item['id']);
            foreach ($items as $itemId => $item) {
                $item->update([
                    'purchase_quantity' => (int) $submitted->get((int) $itemId)['purchase_quantity'],
                ]);
            }
        });

        return redirect()
            ->route('restock-plans.show', $restockPlan)
            ->with('success', 'Draft rencana restock berhasil diperbarui. Stok belum berubah.');
    }

    public function cancel(RestockPlan $restockPlan)
    {
        DB::transaction(function () use ($restockPlan) {
            $plan = RestockPlan::query()
                ->whereKey($restockPlan->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($plan->status === 'draft', 409, 'Hanya draft yang dapat dibatalkan.');

            $plan->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
            ]);
        });

        return redirect()
            ->route('restock-plans.show', $restockPlan)
            ->with('success', 'Draft rencana restock dibatalkan. Stok dan faktur tidak berubah.');
    }

    private function buildCandidates(
        string $periode,
        InventorySalesHistory $salesHistory,
        RestockRecommendationCalculator $calculator,
        PurchaseHistoryLookup $purchaseHistory,
        ?array $productIds = null,
    ): array {
        [$tanggalMulai, $tanggalSelesai, $jumlahHari] = $this->dateRange($periode);
        $penjualan = $salesHistory->productTotals([
            $tanggalMulai->toDateString(),
            $tanggalSelesai->toDateString(),
        ]);
        $produkTerjual = $penjualan->count();
        $totalKuantitas = (float) $penjualan->sum(
            fn ($item) => (float) $item->total_terjual,
        );
        $rataRataKuantitas = $produkTerjual > 0 ? $totalKuantitas / $produkTerjual : 0.0;

        $barangQuery = Barang::query()
            ->where('stok_terverifikasi', true)
            ->orderBy('nama_barang');
        if ($productIds !== null) {
            $barangQuery->whereIn('id_barang', $productIds);
        }

        $candidates = [];
        foreach ($barangQuery->get() as $barang) {
            $penjualanBarang = $penjualan->get($barang->id_barang);
            $jumlahTerjual = (float) ($penjualanBarang?->total_terjual ?? 0);
            $rataRataHarian = $jumlahTerjual / $jumlahHari;
            $rekomendasi = $calculator->calculate(
                (int) $barang->stok,
                (int) $barang->stok_minimum,
                $rataRataHarian,
                (bool) $barang->stok_terverifikasi,
            );

            if ($rekomendasi['jumlah_restock'] <= 0) {
                continue;
            }

            $candidates[$barang->id_barang] = [
                'barang' => $barang,
                'recommended_quantity' => $rekomendasi['jumlah_restock'],
                'rata_rata_harian' => $rataRataHarian,
                'jumlah_terjual' => $jumlahTerjual,
                'nilai_penjualan' => (float) ($penjualanBarang?->nilai_penjualan ?? 0),
                'reason' => $rekomendasi['alasan'],
                'id_supplier' => null,
                'supplier_name' => null,
                'harga_beli' => null,
                'source_faktur_id' => null,
                'tanggal_sumber_harga' => null,
            ];
        }

        if ($candidates !== []) {
            $history = $purchaseHistory->latestForProducts(array_keys($candidates));
            foreach ($candidates as $productId => &$candidate) {
                $latestPurchase = $history['supplier']->get($productId);
                $supplierInvoice = $latestPurchase?->faktur;
                $supplier = $supplierInvoice?->supplier;
                $latestPrice = $history['price']->get($productId);
                $priceInvoice = $latestPrice?->faktur;

                $candidate['id_supplier'] = $supplierInvoice?->id_supplier;
                $candidate['supplier_name'] = $supplier?->nama_supplier;
                $candidate['harga_beli'] = $latestPrice?->harga_beli === null
                    ? null
                    : (float) $latestPrice->harga_beli;
                $candidate['source_faktur_id'] = $priceInvoice?->id_faktur;
                $candidate['tanggal_sumber_harga'] = $priceInvoice?->tanggal_faktur;
            }
            unset($candidate);
        }

        return [
            'tanggal_mulai' => $tanggalMulai,
            'tanggal_selesai' => $tanggalSelesai,
            'jumlah_hari' => $jumlahHari,
            'candidates' => $candidates,
        ];
    }

    private function dateRange(string $periode): array
    {
        $akhir = now()->startOfDay();
        $awal = match ($periode) {
            '7_hari' => $akhir->copy()->subDays(6),
            '30_hari' => $akhir->copy()->subDays(29),
            '90_hari' => $akhir->copy()->subDays(89),
            'bulan_ini' => $akhir->copy()->startOfMonth(),
            'tahun_ini' => $akhir->copy()->startOfYear(),
        };

        return [$awal, $akhir, (int) $awal->diffInDays($akhir) + 1];
    }

    private function costSummary(EloquentCollection $items): array
    {
        $pricedItems = $items->filter(fn (RestockPlanItem $item) => $item->harga_beli_estimasi !== null);
        $total = (float) $pricedItems->sum(
            fn (RestockPlanItem $item) => (float) $item->harga_beli_estimasi * (int) $item->purchase_quantity,
        );
        $allPriced = $items->isNotEmpty() && $pricedItems->count() === $items->count();

        return [
            'total' => $total,
            'known_count' => $pricedItems->count(),
            'item_count' => $items->count(),
            'status' => $allPriced ? 'complete' : ($pricedItems->isNotEmpty() ? 'partial' : 'unavailable'),
        ];
    }
}
