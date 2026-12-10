<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Services\InventorySalesHistory;
use App\Services\RestockRecommendationCalculator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AnalisisPersediaanController extends Controller
{
    public function index(
        Request $request,
        InventorySalesHistory $salesHistory,
        RestockRecommendationCalculator $restockCalculator,
    ) {
        $periodeOptions = [
            '7_hari' => '7 hari terakhir',
            '30_hari' => '30 hari terakhir',
            '90_hari' => '90 hari terakhir',
            'bulan_ini' => 'Bulan ini',
            'tahun_ini' => 'Tahun ini',
        ];

        $validated = $request->validate([
            'periode' => ['nullable', 'string', Rule::in(array_keys($periodeOptions))],
        ]);
        $periode = $validated['periode'] ?? '30_hari';

        $tanggalAkhir = now()->startOfDay();
        $tanggalAwal = match ($periode) {
            '7_hari' => $tanggalAkhir->copy()->subDays(6),
            '30_hari' => $tanggalAkhir->copy()->subDays(29),
            '90_hari' => $tanggalAkhir->copy()->subDays(89),
            'bulan_ini' => $tanggalAkhir->copy()->startOfMonth(),
            'tahun_ini' => $tanggalAkhir->copy()->startOfYear(),
        };
        $jumlahHari = (int) $tanggalAwal->diffInDays($tanggalAkhir) + 1;
        $rentangTanggal = [$tanggalAwal->toDateString(), $tanggalAkhir->toDateString()];

        $penjualanPerBarang = $salesHistory->productTotals($rentangTanggal);
        $jumlahProdukTerjual = $penjualanPerBarang->count();
        $totalKuantitas = (float) $penjualanPerBarang->sum(
            fn ($penjualan) => (float) $penjualan->total_terjual,
        );
        $rataRataKuantitasPerProduk = $jumlahProdukTerjual > 0
            ? $totalKuantitas / $jumlahProdukTerjual
            : 0.0;
        $rataRataHarianPerProduk = $rataRataKuantitasPerProduk / $jumlahHari;
        $jumlahFastMoving = $penjualanPerBarang->filter(
            fn ($penjualan) => (float) $penjualan->total_terjual >= $rataRataKuantitasPerProduk,
        )->count();
        $jumlahSlowMoving = $penjualanPerBarang->filter(
            fn ($penjualan) => (float) $penjualan->total_terjual < $rataRataKuantitasPerProduk,
        )->count();

        $ringkasanStok = Barang::query()
            ->selectRaw('COUNT(*) as total_produk')
            ->selectRaw('COALESCE(SUM(CASE WHEN stok_terverifikasi = 0 THEN 1 ELSE 0 END), 0) as belum_diverifikasi')
            ->selectRaw('COALESCE(SUM(CASE WHEN stok_terverifikasi = 1 AND stok <= stok_minimum THEN 1 ELSE 0 END), 0) as kritis')
            ->selectRaw('COALESCE(SUM(CASE WHEN stok_terverifikasi = 1 AND stok > stok_minimum AND stok <= (1.5 * stok_minimum) THEN 1 ELSE 0 END), 0) as warning')
            ->selectRaw('COALESCE(SUM(CASE WHEN stok_terverifikasi = 1 AND stok > (1.5 * stok_minimum) THEN 1 ELSE 0 END), 0) as aman')
            ->first();

        $inventoryItems = Barang::query()
            ->orderBy('barang.nama_barang')
            ->paginate(25)
            ->withQueryString();

        $inventoryItems->getCollection()->transform(function (Barang $barang) use (
            $penjualanPerBarang,
            $rataRataKuantitasPerProduk,
            $jumlahHari,
            $restockCalculator,
        ) {
            $penjualan = $penjualanPerBarang->get($barang->id_barang);
            $jumlahTerjual = (float) ($penjualan?->total_terjual ?? 0);
            $rataRataHarian = $jumlahTerjual / $jumlahHari;
            $stok = (int) $barang->stok;
            $stokMinimum = (int) $barang->stok_minimum;
            $stokTerverifikasi = (bool) $barang->stok_terverifikasi;

            if ($jumlahTerjual <= 0) {
                $statusPergerakan = 'none';
                $labelPergerakan = 'Tidak Ada Penjualan';
            } elseif ($jumlahTerjual >= $rataRataKuantitasPerProduk) {
                $statusPergerakan = 'fast';
                $labelPergerakan = 'Fast Moving';
            } else {
                $statusPergerakan = 'slow';
                $labelPergerakan = 'Slow Moving';
            }

            if (! $stokTerverifikasi) {
                $statusStok = 'unverified';
                $labelStok = 'Belum Diverifikasi';
            } elseif ($stok <= $stokMinimum) {
                $statusStok = 'critical';
                $labelStok = 'Kritis';
            } elseif ($stok <= 1.5 * $stokMinimum) {
                $statusStok = 'warning';
                $labelStok = 'Warning';
            } else {
                $statusStok = 'safe';
                $labelStok = 'Aman';
            }

            $estimasiHari = $stokTerverifikasi && $rataRataHarian > 0
                ? round($stok / $rataRataHarian, 1)
                : null;
            $rekomendasi = $restockCalculator->calculate(
                $stok,
                $stokMinimum,
                $rataRataHarian,
                $stokTerverifikasi,
            );

            $barang->setAttribute('jumlah_terjual', $jumlahTerjual);
            $barang->setAttribute('nilai_penjualan', (float) ($penjualan?->nilai_penjualan ?? 0));
            $barang->setAttribute('rata_rata_harian', $rataRataHarian);
            $barang->setAttribute('estimasi_hari', $estimasiHari);
            $barang->setAttribute('status_pergerakan', $statusPergerakan);
            $barang->setAttribute('label_pergerakan', $labelPergerakan);
            $barang->setAttribute('status_stok', $statusStok);
            $barang->setAttribute('label_stok', $labelStok);
            $barang->setAttribute('target_stok', $rekomendasi['target_stok']);
            $barang->setAttribute('jumlah_restock', $rekomendasi['jumlah_restock']);
            $barang->setAttribute('alasan_restock', $rekomendasi['alasan']);

            return $barang;
        });

        return view('persediaan.analisis', [
            'periode' => $periode,
            'periodeOptions' => $periodeOptions,
            'tanggalMulai' => $tanggalAwal->copy()->locale('id')->translatedFormat('d F Y'),
            'tanggalSelesai' => $tanggalAkhir->copy()->locale('id')->translatedFormat('d F Y'),
            'jumlahHari' => $jumlahHari,
            'rataRataHarianPerProduk' => $rataRataHarianPerProduk,
            'inventorySummary' => [
                'total_produk' => (int) $ringkasanStok->total_produk,
                'fast_moving' => $jumlahFastMoving,
                'slow_moving' => $jumlahSlowMoving,
                'tidak_ada_penjualan' => max(0, (int) $ringkasanStok->total_produk - $jumlahProdukTerjual),
                'kritis' => (int) $ringkasanStok->kritis,
                'warning' => (int) $ringkasanStok->warning,
                'aman' => (int) $ringkasanStok->aman,
                'belum_diverifikasi' => (int) $ringkasanStok->belum_diverifikasi,
            ],
            'inventoryItems' => $inventoryItems,
        ]);
    }
}
