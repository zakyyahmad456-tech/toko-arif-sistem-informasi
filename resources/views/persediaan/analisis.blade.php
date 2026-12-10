@extends('layouts.app')

@section('title', 'Analisis Persediaan')

@push('styles')
<style>
    .inventory-page { display: grid; gap: 20px; }
    .inventory-heading { display: flex; justify-content: space-between; align-items: flex-end; gap: 18px; }
    .inventory-eyebrow { color: #f5a623; font-size: 11px; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; margin-bottom: 7px; }
    .inventory-heading h1 { color: #e8eaf0; font: 800 24px/1.2 'Syne', sans-serif; }
    .inventory-heading p { color: #8b91a3; font-size: 12px; margin-top: 7px; max-width: 650px; line-height: 1.6; }
    .inventory-filter { display: flex; align-items: flex-end; gap: 9px; }
    .inventory-filter label { display: block; color: #8b91a3; font-size: 11px; font-weight: 700; margin-bottom: 6px; }
    .inventory-filter select { min-width: 160px; border: 1px solid #2e3447; border-radius: 9px; background: #1a1e28; color: #e8eaf0; padding: 10px 12px; font: inherit; font-size: 12px; }
    .inventory-filter button { border: 0; border-radius: 9px; background: #f5a623; color: #17191f; padding: 11px 15px; font: inherit; font-size: 12px; font-weight: 800; cursor: pointer; }
    .inventory-filter button:hover { background: #ffc15a; }
    .inventory-period { color: #737b8f; font-size: 11px; margin-top: -12px; }
    .inventory-note { border: 1px solid rgba(245,166,35,.18); border-radius: 10px; background: rgba(245,166,35,.06); color: #b6a27f; font-size: 11px; line-height: 1.6; padding: 11px 14px; }
    .inventory-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
    .inventory-kpi { min-width: 0; border: 1px solid #252a38; border-radius: 12px; background: linear-gradient(145deg, #1a1e28, #171a23); padding: 15px 16px; }
    .inventory-kpi-label { color: #9299aa; font-size: 10px; font-weight: 700; }
    .inventory-kpi-value { color: #f2f3f6; font: 800 22px/1.2 'Syne', sans-serif; margin-top: 8px; }
    .inventory-kpi-hint { color: #71798c; font-size: 9px; margin-top: 5px; }
    .inventory-panel { min-width: 0; border: 1px solid #252a38; border-radius: 13px; background: #171a23; overflow: hidden; }
    .inventory-panel-header { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 16px 18px; border-bottom: 1px solid #252a38; }
    .inventory-panel-title { color: #e8eaf0; font-size: 13px; font-weight: 800; }
    .inventory-panel-subtitle { color: #737b8f; font-size: 10px; margin-top: 4px; }
    .inventory-table-scroll { overflow-x: auto; }
    .inventory-table { min-width: 1160px; font-size: 11px; }
    .inventory-table th { padding: 11px 12px; font-size: 9px; letter-spacing: .06em; }
    .inventory-table td { padding: 12px; font-size: 11px; }
    .inventory-table tbody tr:hover td { background: rgba(255,255,255,.025); }
    .inventory-product { color: #e8eaf0; font-weight: 700; }
    .inventory-code { color: #737b8f; font: 10px 'Courier New', monospace; margin-top: 4px; }
    .inventory-value { color: #d9dce4; font-weight: 700; white-space: nowrap; }
    .inventory-subvalue { color: #737b8f; font-size: 9px; margin-top: 4px; }
    .inventory-badge { display: inline-flex; align-items: center; white-space: nowrap; border-radius: 20px; padding: 4px 8px; font-size: 9px; font-weight: 800; }
    .inventory-badge.fast { color: #f5b84f; background: rgba(245,166,35,.13); }
    .inventory-badge.slow { color: #60a5fa; background: rgba(59,130,246,.13); }
    .inventory-badge.none { color: #9ca3af; background: rgba(156,163,175,.12); }
    .inventory-badge.critical { color: #f87171; background: rgba(239,68,68,.13); }
    .inventory-badge.warning { color: #fbbf24; background: rgba(245,158,11,.13); }
    .inventory-badge.safe { color: #4ade80; background: rgba(34,197,94,.12); }
    .inventory-badge.unverified { color: #c4b5fd; background: rgba(139,92,246,.15); }
    .inventory-restock { color: #f5b84f; font-weight: 800; white-space: nowrap; }
    .inventory-no-restock { color: #8b91a3; font-weight: 700; }
    .inventory-reason { color: #81899b; font-size: 9px; line-height: 1.5; min-width: 195px; max-width: 240px; }
    .inventory-empty { color: #8b91a3; padding: 28px !important; text-align: center; }
    .inventory-pagination { padding: 13px 17px; border-top: 1px solid #252a38; color: #9299aa; font-size: 11px; }
    .inventory-pagination nav { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
    .inventory-pagination a, .inventory-pagination span { color: #b7bdc9; }
    .inventory-pagination svg { width: 18px; height: 18px; }
    .inventory-pagination [aria-current="page"] span { color: #17191f; background: #f5a623; border-color: #f5a623; }
    .inventory-pagination .hidden { display: none; }
    @media (max-width: 1000px) {
        .inventory-kpis { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        .inventory-heading { align-items: stretch; flex-direction: column; }
        .inventory-filter { align-self: flex-start; }
    }
    @media (max-width: 620px) {
        .inventory-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
        .inventory-kpi { padding: 12px; }
        .inventory-kpi-value { font-size: 19px; }
        .inventory-filter { width: 100%; }
        .inventory-filter > div { flex: 1; }
        .inventory-filter select { width: 100%; min-width: 0; }
        .inventory-panel-header { align-items: flex-start; flex-direction: column; }
    }
</style>
@endpush

@section('content')
<main class="inventory-page">
    <header class="inventory-heading">
        <div>
            <div class="inventory-eyebrow">Performa dan ketersediaan barang</div>
            <h1>Analisis Persediaan</h1>
            <p>Identifikasi produk bergerak cepat, kondisi stok terverifikasi, estimasi daya tahan, dan kebutuhan restock berdasarkan penjualan aktual.</p>
        </div>
        <form class="inventory-filter" method="GET" action="{{ route('persediaan.analisis') }}">
            <div>
                <label for="periode">Periode analisis penjualan</label>
                <select id="periode" name="periode">
                    @foreach($periodeOptions as $key => $label)
                        <option value="{{ $key }}" @selected($periode === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit">Terapkan</button>
        </form>
    </header>

    <div class="inventory-period">
        Penjualan {{ $tanggalMulai }} s.d. {{ $tanggalSelesai }} · {{ $jumlahHari }} hari kalender
    </div>

    <div class="inventory-note">
        Fast/slow moving dibandingkan dengan rata-rata harian produk yang memiliki penjualan. Stok belum diverifikasi tidak digunakan untuk estimasi stok habis maupun rekomendasi jumlah restock.
    </div>

    <section class="inventory-kpis" aria-label="Ringkasan persediaan">
        <article class="inventory-kpi">
            <div class="inventory-kpi-label">Total produk</div>
            <div class="inventory-kpi-value">{{ number_format($inventorySummary['total_produk'], 0, ',', '.') }}</div>
            <div class="inventory-kpi-hint">Seluruh barang terdaftar</div>
        </article>
        <article class="inventory-kpi">
            <div class="inventory-kpi-label">Fast moving</div>
            <div class="inventory-kpi-value">{{ number_format($inventorySummary['fast_moving'], 0, ',', '.') }}</div>
            <div class="inventory-kpi-hint">Rata-rata ≥ benchmark penjualan</div>
        </article>
        <article class="inventory-kpi">
            <div class="inventory-kpi-label">Slow moving</div>
            <div class="inventory-kpi-value">{{ number_format($inventorySummary['slow_moving'], 0, ',', '.') }}</div>
            <div class="inventory-kpi-hint">Ada penjualan di bawah benchmark</div>
        </article>
        <article class="inventory-kpi">
            <div class="inventory-kpi-label">Tidak ada penjualan</div>
            <div class="inventory-kpi-value">{{ number_format($inventorySummary['tidak_ada_penjualan'], 0, ',', '.') }}</div>
            <div class="inventory-kpi-hint">Dalam periode yang dipilih</div>
        </article>
        <article class="inventory-kpi">
            <div class="inventory-kpi-label">Stok kritis</div>
            <div class="inventory-kpi-value">{{ number_format($inventorySummary['kritis'], 0, ',', '.') }}</div>
            <div class="inventory-kpi-hint">Stok ≤ stok minimum</div>
        </article>
        <article class="inventory-kpi">
            <div class="inventory-kpi-label">Stok warning</div>
            <div class="inventory-kpi-value">{{ number_format($inventorySummary['warning'], 0, ',', '.') }}</div>
            <div class="inventory-kpi-hint">Di atas minimum hingga 1,5× minimum</div>
        </article>
        <article class="inventory-kpi">
            <div class="inventory-kpi-label">Stok aman</div>
            <div class="inventory-kpi-value">{{ number_format($inventorySummary['aman'], 0, ',', '.') }}</div>
            <div class="inventory-kpi-hint">Stok &gt; 1,5× stok minimum</div>
        </article>
        <article class="inventory-kpi">
            <div class="inventory-kpi-label">Belum diverifikasi</div>
            <div class="inventory-kpi-value">{{ number_format($inventorySummary['belum_diverifikasi'], 0, ',', '.') }}</div>
            <div class="inventory-kpi-hint">Perlu hitung stok fisik</div>
        </article>
    </section>

    <section class="inventory-panel" aria-label="Tabel analisis produk">
        <header class="inventory-panel-header">
            <div>
                <div class="inventory-panel-title">Analisis per produk</div>
                <div class="inventory-panel-subtitle">
                    Rata-rata penjualan produk terjual: {{ number_format($rataRataHarianPerProduk, 2, ',', '.') }} unit/hari · Target restock: 7 hari + stok minimum
                </div>
            </div>
            <div class="inventory-panel-subtitle">Menampilkan {{ $inventoryItems->firstItem() ?? 0 }}–{{ $inventoryItems->lastItem() ?? 0 }} dari {{ $inventoryItems->total() }} produk</div>
        </header>
        <div class="inventory-table-scroll">
            <table class="inventory-table">
                <thead>
                    <tr>
                        <th>Produk</th>
                        <th>Pergerakan</th>
                        <th>Penjualan periode</th>
                        <th>Rata-rata/hari</th>
                        <th>Stok saat ini</th>
                        <th>Status stok</th>
                        <th>Estimasi habis</th>
                        <th>Rekomendasi restock</th>
                        <th>Alasan</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($inventoryItems as $item)
                        <tr>
                            <td>
                                <div class="inventory-product">{{ $item->nama_barang }}</div>
                                <div class="inventory-code">{{ $item->id_barang }}</div>
                            </td>
                            <td>
                                <span class="inventory-badge {{ $item->status_pergerakan }}">
                                    {{ $item->label_pergerakan }}
                                </span>
                            </td>
                            <td>
                                <div class="inventory-value">{{ number_format($item->jumlah_terjual, 0, ',', '.') }} unit</div>
                                <div class="inventory-subvalue">Rp {{ number_format($item->nilai_penjualan, 0, ',', '.') }}</div>
                            </td>
                            <td class="inventory-value">{{ number_format($item->rata_rata_harian, 2, ',', '.') }} unit</td>
                            <td>
                                @if($item->stok_terverifikasi)
                                    <div class="inventory-value">{{ number_format($item->stok, 0, ',', '.') }} {{ $item->satuan }}</div>
                                    <div class="inventory-subvalue">Minimum {{ number_format($item->stok_minimum, 0, ',', '.') }}</div>
                                @else
                                    <div class="inventory-subvalue">Belum diverifikasi</div>
                                @endif
                            </td>
                            <td>
                                <span class="inventory-badge {{ $item->status_stok }}">
                                    {{ $item->label_stok }}
                                </span>
                            </td>
                            <td>
                                @if(! $item->stok_terverifikasi)
                                    <span class="inventory-subvalue">Belum dapat dihitung</span>
                                @elseif($item->estimasi_hari !== null)
                                    <span class="inventory-value">{{ number_format($item->estimasi_hari, 1, ',', '.') }} hari</span>
                                @else
                                    <span class="inventory-subvalue">Belum dapat dihitung</span>
                                @endif
                            </td>
                            <td>
                                @if(! $item->stok_terverifikasi)
                                    <span class="inventory-subvalue">Verifikasi stok terlebih dahulu</span>
                                @elseif($item->jumlah_restock > 0)
                                    <span class="inventory-restock">{{ number_format($item->jumlah_restock, 0, ',', '.') }} unit</span>
                                @else
                                    <span class="inventory-no-restock">Belum perlu restock</span>
                                @endif
                            </td>
                            <td class="inventory-reason">{{ $item->alasan_restock }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="inventory-empty">Belum ada data barang.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($inventoryItems->hasPages())
            <div class="inventory-pagination">{{ $inventoryItems->links() }}</div>
        @endif
    </section>
</main>
@endsection
