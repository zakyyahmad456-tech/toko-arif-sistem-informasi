@extends('layouts.app')

@section('title', 'Analisis Penjualan')

@push('styles')
<style>
    .sales-dashboard { display: grid; gap: 22px; }
    .sales-heading { display: flex; justify-content: space-between; align-items: flex-end; gap: 20px; }
    .sales-eyebrow { color: #f5a623; font-size: 11px; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; margin-bottom: 7px; }
    .sales-heading h1 { color: var(--text); font: 800 25px/1.2 'Syne', sans-serif; }
    .sales-heading p { color: var(--muted); font-size: 13px; margin-top: 7px; }
    .period-form { display: flex; align-items: flex-end; gap: 9px; }
    .period-form label { display: block; color: var(--muted); font-size: 11px; font-weight: 700; margin-bottom: 6px; }
    .period-form select { min-width: 165px; border: 1px solid var(--border2); border-radius: 9px; background: var(--bg3); color: var(--text); padding: 10px 12px; font: inherit; font-size: 12px; }
    .period-form button { border: 0; border-radius: 9px; background: #f5a623; color: #17191f; padding: 11px 15px; font: inherit; font-size: 12px; font-weight: 800; cursor: pointer; }
    .period-form button:hover { background: #ffc15a; }
    .period-range { color: var(--muted); font-size: 11px; margin-top: -13px; }
    .sales-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
    .sales-kpi { min-width: 0; background: linear-gradient(145deg, var(--bg3), var(--bg2)); border: 1px solid var(--border); border-radius: 14px; padding: 18px; position: relative; overflow: hidden; }
    .sales-kpi::after { content: ''; position: absolute; width: 78px; height: 78px; border-radius: 50%; right: -24px; top: -25px; background: rgba(245,166,35,.07); }
    .sales-kpi-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; color: var(--muted); font-size: 11px; font-weight: 700; }
    .sales-kpi-icon { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 9px; background: rgba(245,166,35,.12); color: #f5a623; font-size: 16px; }
    .sales-kpi-value { color: var(--text); font: 800 clamp(19px, 2vw, 25px)/1.2 'Syne', sans-serif; margin-top: 17px; overflow-wrap: anywhere; }
    .sales-kpi-note { color: var(--muted); font-size: 10px; margin-top: 7px; }
    .sales-panels { display: grid; grid-template-columns: minmax(0, 1.65fr) minmax(300px, 1fr); gap: 16px; }
    .sales-panel { min-width: 0; background: var(--bg2); border: 1px solid var(--border); border-radius: 14px; overflow: hidden; }
    .sales-panel-header { padding: 17px 19px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; gap: 12px; }
    .sales-panel-title { color: var(--text); font-size: 13px; font-weight: 800; }
    .sales-panel-subtitle { color: var(--muted); font-size: 10px; margin-top: 4px; }
    .sales-panel-content { padding: 17px 19px; }
    .sales-chart-wrap { height: 280px; position: relative; }
    .chart-unavailable { color: var(--muted); font-size: 12px; padding: 18px 0; }
    .top-product-list { display: grid; gap: 17px; }
    .top-product { display: grid; grid-template-columns: 27px minmax(0, 1fr) auto; align-items: start; gap: 10px; }
    .product-rank { display: grid; place-items: center; width: 25px; height: 25px; border-radius: 8px; background: var(--border); color: var(--muted); font-size: 10px; font-weight: 800; }
    .product-rank.first { background: rgba(245,166,35,.16); color: #f5a623; }
    .product-name { color: var(--text); font-size: 11px; font-weight: 700; overflow-wrap: anywhere; }
    .product-meta { color: var(--muted); font-size: 10px; margin-top: 4px; }
    .product-value { color: var(--text); font-size: 10px; font-weight: 700; text-align: right; white-space: nowrap; }
    .product-bar-bg { height: 4px; background: var(--border); border-radius: 4px; margin-top: 8px; overflow: hidden; }
    .product-bar-fill { height: 100%; background: linear-gradient(90deg, #e99417, #ffc15a); border-radius: inherit; }
    .empty-products { color: var(--muted); font-size: 12px; padding: 20px 0; text-align: center; }
    .master-data-section { display: grid; gap: 12px; }
    .master-data-title { color: var(--muted); font-size: 11px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
    .master-data-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
    .master-data-card { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 14px 16px; border: 1px solid var(--border); border-radius: 11px; background: var(--bg2); color: var(--muted); font-size: 11px; text-decoration: none; }
    .master-data-card:hover { border-color: #49402d; color: #f5a623; }
    .master-data-card strong { color: var(--text); font: 700 16px 'Syne', sans-serif; }
    @media (max-width: 1050px) {
        .sales-panels { grid-template-columns: 1fr; }
        .sales-kpis, .master-data-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 650px) {
        .sales-heading { align-items: stretch; flex-direction: column; }
        .period-form { align-items: flex-end; }
        .period-form > div { flex: 1; }
        .period-form select { width: 100%; min-width: 0; }
        .sales-kpis { gap: 9px; }
        .sales-kpi { padding: 14px; }
        .sales-kpi-value { font-size: 19px; }
        .sales-chart-wrap { height: 240px; }
        .master-data-grid { gap: 8px; }
        .master-data-card { padding: 12px; flex-direction: column; align-items: flex-start; }
    }
</style>
@endpush

@section('content')
<main class="sales-dashboard">
    <header class="sales-heading">
        <div>
            <div class="sales-eyebrow">Ringkasan usaha</div>
            <h1>Analisis Penjualan</h1>
            <p>Pantau omzet, aktivitas transaksi, dan produk unggulan toko.</p>
        </div>
        <form class="period-form" method="GET" action="{{ route('dashboard') }}">
            <div>
                <label for="periode">Periode analisis</label>
                <select id="periode" name="periode">
                    @foreach($periodeOptions as $key => $label)
                        <option value="{{ $key }}" @selected($periode === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit">Terapkan</button>
        </form>
    </header>

    <div class="period-range">Periode {{ $rentangLabel }} · hanya transaksi aktif</div>

    <section class="sales-kpis" aria-label="Indikator penjualan">
        <article class="sales-kpi">
            <div class="sales-kpi-head"><span>Total omzet</span><span class="sales-kpi-icon" aria-hidden="true">↗</span></div>
            <div class="sales-kpi-value">Rp {{ number_format($totalOmzet, 0, ',', '.') }}</div>
            <div class="sales-kpi-note">Nilai nota aktif pada periode terpilih</div>
        </article>
        <article class="sales-kpi">
            <div class="sales-kpi-head"><span>Jumlah transaksi</span><span class="sales-kpi-icon" aria-hidden="true">▤</span></div>
            <div class="sales-kpi-value">{{ number_format($jumlahTransaksi, 0, ',', '.') }}</div>
            <div class="sales-kpi-note">Nota yang tidak dibatalkan</div>
        </article>
        <article class="sales-kpi">
            <div class="sales-kpi-head"><span>Barang terjual</span><span class="sales-kpi-icon" aria-hidden="true">◉</span></div>
            <div class="sales-kpi-value">{{ number_format($totalBarangTerjual, 0, ',', '.') }}</div>
            <div class="sales-kpi-note">Akumulasi kuantitas detail aktif</div>
        </article>
        <article class="sales-kpi">
            <div class="sales-kpi-head"><span>Rata-rata transaksi</span><span class="sales-kpi-icon" aria-hidden="true">⌁</span></div>
            <div class="sales-kpi-value">Rp {{ number_format($rataRataTransaksi, 0, ',', '.') }}</div>
            <div class="sales-kpi-note">Omzet dibagi jumlah nota aktif</div>
        </article>
    </section>

    <section class="sales-panels" aria-label="Tren dan produk terlaris">
        <article class="sales-panel">
            <div class="sales-panel-header">
                <div>
                    <div class="sales-panel-title">Tren omzet</div>
                    <div class="sales-panel-subtitle">
                        {{ $salesChart['granularity'] === 'monthly' ? 'Ringkasan per bulan' : 'Perkembangan harian' }} · {{ $periodeOptions[$periode] }}
                    </div>
                </div>
            </div>
            <div class="sales-panel-content">
                <div class="sales-chart-wrap">
                    <canvas id="salesChart" role="img" aria-label="Grafik tren omzet penjualan"></canvas>
                    <p id="chart-unavailable" class="chart-unavailable" hidden>Grafik tidak dapat dimuat. Silakan muat ulang halaman.</p>
                </div>
            </div>
        </article>

        <article class="sales-panel">
            <div class="sales-panel-header">
                <div>
                    <div class="sales-panel-title">5 produk terlaris</div>
                    <div class="sales-panel-subtitle">Diurutkan berdasarkan kuantitas terjual</div>
                </div>
            </div>
            <div class="sales-panel-content">
                @php $maxTerjual = max(1, (int) $produkTerlaris->max('total_terjual')); @endphp
                <div class="top-product-list">
                    @forelse($produkTerlaris as $index => $produk)
                        @php $barPct = round(((int) $produk->total_terjual / $maxTerjual) * 100); @endphp
                        <div class="top-product">
                            <span class="product-rank {{ $index === 0 ? 'first' : '' }}">{{ $index + 1 }}</span>
                            <div>
                                <div class="product-name">{{ $produk->barang?->nama_barang ?? $produk->id_barang }}</div>
                                <div class="product-meta">{{ number_format($produk->total_terjual, 0, ',', '.') }} unit terjual</div>
                                <div class="product-bar-bg"><div class="product-bar-fill" style="width:{{ $barPct }}%"></div></div>
                            </div>
                            <div class="product-value">Rp {{ number_format($produk->total_nilai, 0, ',', '.') }}</div>
                        </div>
                    @empty
                        <div class="empty-products">Belum ada penjualan pada periode ini.</div>
                    @endforelse
                </div>
            </div>
        </article>
    </section>

    @if(Auth::user()->isAdmin())
    <section class="master-data-section" aria-label="Data operasional">
        <div class="master-data-title">Data operasional</div>
        <div class="master-data-grid">
            <a href="{{ route('barang.index') }}" class="master-data-card"><span>Total barang</span><strong>{{ number_format($totalBarang, 0, ',', '.') }}</strong></a>
            <a href="{{ route('customer.index') }}" class="master-data-card"><span>Total customer</span><strong>{{ number_format($totalCustomer, 0, ',', '.') }}</strong></a>
            <a href="{{ route('supplier.index') }}" class="master-data-card"><span>Total supplier</span><strong>{{ number_format($totalSupplier, 0, ',', '.') }}</strong></a>
            <a href="{{ route('pegawai.index') }}" class="master-data-card"><span>Total pegawai</span><strong>{{ number_format($totalPegawai, 0, ',', '.') }}</strong></a>
        </div>
    </section>
    @endif
</main>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const canvas = document.getElementById('salesChart');
    if (!window.Chart || !canvas) {
        document.getElementById('chart-unavailable').hidden = false;
        return;
    }

    const labels = @json($salesChart['labels']);
    const values = @json($salesChart['values']);
    const styles = getComputedStyle(document.documentElement);
    Chart.defaults.color = styles.getPropertyValue('--muted').trim();
    Chart.defaults.borderColor = styles.getPropertyValue('--border').trim();

    new Chart(canvas, {
        type: 'line',
        data: {
            labels,
            datasets: [{
                label: 'Omzet',
                data: values,
                borderColor: '#f5a623',
                backgroundColor: 'rgba(245,166,35,.10)',
                borderWidth: 2,
                pointBackgroundColor: '#ffc15a',
                pointBorderColor: styles.getPropertyValue('--bg2').trim(),
                pointBorderWidth: 2,
                pointRadius: labels.length > 14 ? 2 : 3,
                tension: .32,
                fill: true
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { intersect: false, mode: 'index' },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: styles.getPropertyValue('--bg3').trim(),
                    borderColor: styles.getPropertyValue('--border2').trim(),
                    borderWidth: 1,
                    titleColor: styles.getPropertyValue('--text').trim(),
                    bodyColor: styles.getPropertyValue('--text').trim(),
                    padding: 10,
                    callbacks: { label: context => ' Rp ' + context.raw.toLocaleString('id-ID') }
                }
            },
            scales: {
                x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 10, font: { size: 10 } } },
                y: {
                    beginAtZero: true,
                    grid: { color: 'rgba(37,42,56,.8)' },
                    ticks: {
                        font: { size: 10 },
                        callback: value => value >= 1000000
                            ? 'Rp ' + (value / 1000000).toLocaleString('id-ID') + ' jt'
                            : 'Rp ' + Number(value).toLocaleString('id-ID')
                    }
                }
            }
        }
    });
});
</script>
@endpush
