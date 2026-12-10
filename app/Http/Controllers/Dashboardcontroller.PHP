<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\Customer;
use App\Models\DetailNota;
use App\Models\Nota;
use App\Models\Pegawai;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $periodeOptions = [
            'hari_ini' => 'Hari ini',
            '7_hari' => '7 hari terakhir',
            '30_hari' => '30 hari terakhir',
            'bulan_ini' => 'Bulan ini',
            'tahun_ini' => 'Tahun ini',
        ];

        $validated = $request->validate([
            'periode' => ['nullable', 'string', Rule::in(array_keys($periodeOptions))],
        ]);
        $periode = $validated['periode'] ?? '30_hari';

        $hariIni = now()->startOfDay();
        $tanggalAkhir = $hariIni->copy();
        $tanggalAwal = match ($periode) {
            'hari_ini' => $hariIni->copy(),
            '7_hari' => $hariIni->copy()->subDays(6),
            '30_hari' => $hariIni->copy()->subDays(29),
            'bulan_ini' => $hariIni->copy()->startOfMonth(),
            'tahun_ini' => $hariIni->copy()->startOfYear(),
        };
        $rentangTanggal = [$tanggalAwal->toDateString(), $tanggalAkhir->toDateString()];

        $ringkasan = Nota::query()
            ->whereBetween('tanggal_nota', $rentangTanggal)
            ->selectRaw('COALESCE(SUM(total_jumlah_nota), 0) as total_omzet')
            ->selectRaw('COUNT(*) as jumlah_transaksi')
            ->first();

        $totalOmzet = (float) $ringkasan->total_omzet;
        $jumlahTransaksi = (int) $ringkasan->jumlah_transaksi;
        $rataRataTransaksi = $jumlahTransaksi > 0
            ? $totalOmzet / $jumlahTransaksi
            : 0.0;

        $detailPeriode = fn () => DetailNota::query()
            ->whereHas('nota', fn ($query) => $query->whereBetween('tanggal_nota', $rentangTanggal));

        $totalBarangTerjual = (int) $detailPeriode()->sum('banyaknya');

        $produkTerlaris = $detailPeriode()
            ->whereNotNull('id_barang')
            ->select('id_barang')
            ->selectRaw('SUM(banyaknya) as total_terjual')
            ->selectRaw('SUM(subtotal_nota) as total_nilai')
            ->with('barang:id_barang,nama_barang')
            ->groupBy('id_barang')
            ->orderByDesc('total_terjual')
            ->orderBy('id_barang')
            ->limit(5)
            ->get();

        $penjualanPerTanggal = Nota::query()
            ->whereBetween('tanggal_nota', $rentangTanggal)
            ->select('tanggal_nota')
            ->selectRaw('SUM(total_jumlah_nota) as total')
            ->groupBy('tanggal_nota')
            ->orderBy('tanggal_nota')
            ->get();

        $totalPerBucket = [];
        foreach ($penjualanPerTanggal as $penjualan) {
            $tanggal = (string) $penjualan->tanggal_nota;
            $bucket = $periode === 'tahun_ini' ? substr($tanggal, 0, 7) : $tanggal;
            $totalPerBucket[$bucket] = ($totalPerBucket[$bucket] ?? 0) + (float) $penjualan->total;
        }

        $labelGrafik = [];
        $nilaiGrafik = [];
        $cursor = $periode === 'tahun_ini'
            ? $tanggalAwal->copy()->startOfMonth()
            : $tanggalAwal->copy();
        $akhirIterasi = $periode === 'tahun_ini'
            ? $tanggalAkhir->copy()->startOfMonth()
            : $tanggalAkhir->copy();

        while ($cursor->lessThanOrEqualTo($akhirIterasi)) {
            $bucket = $periode === 'tahun_ini'
                ? $cursor->format('Y-m')
                : $cursor->toDateString();
            $labelGrafik[] = $periode === 'tahun_ini'
                ? $cursor->copy()->locale('id')->translatedFormat('M')
                : $cursor->copy()->locale('id')->translatedFormat('d M');
            $nilaiGrafik[] = (float) ($totalPerBucket[$bucket] ?? 0);

            if ($periode === 'tahun_ini') {
                $cursor->addMonth();
            } else {
                $cursor->addDay();
            }
        }

        $isAdmin = auth()->user()?->isAdmin() ?? false;
        $totalBarang = $isAdmin ? Barang::count() : 0;
        $totalCustomer = $isAdmin ? Customer::count() : 0;
        $totalSupplier = $isAdmin ? Supplier::count() : 0;
        $totalPegawai = $isAdmin ? Pegawai::count() : 0;

        return view('dashboard', [
            'periode' => $periode,
            'periodeOptions' => $periodeOptions,
            'rentangLabel' => $tanggalAwal->copy()->locale('id')->translatedFormat('d F Y')
                .' s.d. '
                .$tanggalAkhir->copy()->locale('id')->translatedFormat('d F Y'),
            'totalOmzet' => $totalOmzet,
            'jumlahTransaksi' => $jumlahTransaksi,
            'totalBarangTerjual' => $totalBarangTerjual,
            'rataRataTransaksi' => $rataRataTransaksi,
            'salesChart' => [
                'labels' => $labelGrafik,
                'values' => $nilaiGrafik,
                'granularity' => $periode === 'tahun_ini' ? 'monthly' : 'daily',
            ],
            'produkTerlaris' => $produkTerlaris,
            'totalBarang' => $totalBarang,
            'totalCustomer' => $totalCustomer,
            'totalSupplier' => $totalSupplier,
            'totalPegawai' => $totalPegawai,
        ]);
    }
}
