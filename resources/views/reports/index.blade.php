@extends('layouts.app')

@section('title', 'Laporan')

@push('styles')
<style>
    .report-page { display: grid; gap: 20px; }
    .report-heading { display: flex; justify-content: space-between; align-items: flex-end; gap: 18px; }
    .report-heading h1 { font: 800 25px/1.2 'Syne', sans-serif; color: var(--text); }
    .report-heading p, .report-period { color: var(--muted); font-size: 12px; margin-top: 7px; }
    .report-actions { display: flex; gap: 8px; flex-wrap: wrap; }
    .report-filter { display: grid; grid-template-columns: minmax(170px, 1.2fr) repeat(2, minmax(140px, 1fr)) auto; gap: 12px; align-items: end; }
    .report-filter .form-group { margin: 0; }
    .report-filter .btn { min-height: 39px; justify-content: center; }
    .report-cards { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
    .report-metric { min-width: 0; padding: 17px 18px; border: 1px solid var(--border); border-radius: 12px; background: var(--bg2); }
    .report-metric-label { color: var(--muted); font-size: 11px; font-weight: 700; }
    .report-metric-value { color: var(--text); font: 800 clamp(19px, 2vw, 25px)/1.2 'Syne', sans-serif; margin-top: 10px; overflow-wrap: anywhere; }
    .report-note { padding: 12px 15px; border: 1px solid var(--border); border-radius: 9px; color: var(--muted); background: var(--bg3); font-size: 12px; line-height: 1.6; }
    .report-products { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
    .report-products .card-header { align-items: flex-start; }
    .report-products .card-title { color: var(--text); }
    .report-products .table-wrap td:last-child, .report-products .table-wrap th:last-child { text-align: right; }
    .report-table td { white-space: nowrap; }
    .report-table .description-cell { white-space: normal; min-width: 180px; }
    .report-pagination { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 14px 18px; color: var(--muted); font-size: 12px; }
    .report-empty { text-align: center; padding: 34px 16px; color: var(--muted); }
    @media (max-width: 850px) {
        .report-filter { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .report-filter .filter-kind { grid-column: 1 / -1; }
        .report-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 600px) {
        .report-heading { align-items: stretch; flex-direction: column; }
        .report-heading h1 { font-size: 22px; }
        .report-actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .report-actions .btn { justify-content: center; }
        .report-filter { grid-template-columns: 1fr; }
        .report-filter .filter-kind { grid-column: auto; }
        .report-cards, .report-products { grid-template-columns: 1fr; }
        .report-pagination { padding: 12px; }
    }
    @media print {
        .sidebar, .topbar, .report-filter, .report-actions, .report-pagination { display: none !important; }
        .main { margin: 0 !important; }
        .content { padding: 0 !important; }
        .report-page { gap: 12px; }
    }
</style>
@endpush

@section('content')
<main class="report-page">
    <header class="report-heading">
        <div>
            <h1>Laporan {{ $report['title'] }}</h1>
            <p>Ringkasan transaksi dan pergerakan persediaan berdasarkan data tersimpan.</p>
        </div>
        <div class="report-actions">
            <a class="btn btn-secondary" href="{{ route('reports.export', ['format' => 'pdf', 'jenis' => $reportType, 'tanggal_mulai' => $startDate->toDateString(), 'tanggal_selesai' => $endDate->toDateString()]) }}">Unduh PDF</a>
            <a class="btn btn-primary" href="{{ route('reports.export', ['format' => 'excel', 'jenis' => $reportType, 'tanggal_mulai' => $startDate->toDateString(), 'tanggal_selesai' => $endDate->toDateString()]) }}">Ekspor Excel (.csv)</a>
        </div>
    </header>

    <section class="card">
        <div class="card-body">
            <form class="report-filter" method="GET" action="{{ route('reports.index') }}">
                <div class="form-group filter-kind">
                    <label for="jenis">Jenis laporan</label>
                    <select id="jenis" name="jenis">
                        @foreach($reportOptions as $value => $label)
                            <option value="{{ $value }}" @selected($reportType === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label for="tanggal_mulai">Dari tanggal</label>
                    <input id="tanggal_mulai" type="date" name="tanggal_mulai" value="{{ $startDate->toDateString() }}" max="{{ now()->toDateString() }}" required>
                </div>
                <div class="form-group">
                    <label for="tanggal_selesai">Sampai tanggal</label>
                    <input id="tanggal_selesai" type="date" name="tanggal_selesai" value="{{ $endDate->toDateString() }}" max="{{ now()->toDateString() }}" required>
                </div>
                <button class="btn btn-primary" type="submit">Terapkan filter</button>
            </form>
            <p class="report-period">Periode laporan: {{ $periodLabel }}</p>
        </div>
    </section>

    @if(in_array($reportType, ['penjualan', 'pembelian'], true))
        <section class="report-cards" aria-label="Ringkasan laporan">
            <article class="report-metric">
                <div class="report-metric-label">{{ $reportType === 'penjualan' ? 'Total penjualan' : 'Total pembelian' }}</div>
                <div class="report-metric-value">Rp {{ number_format($report['summary']['total'], 0, ',', '.') }}</div>
            </article>
            <article class="report-metric">
                <div class="report-metric-label">{{ $reportType === 'penjualan' ? 'Nota aktif' : 'Faktur aktif' }}</div>
                <div class="report-metric-value">{{ number_format($report['summary']['transaksi'], 0, ',', '.') }}</div>
            </article>
            <article class="report-metric">
                <div class="report-metric-label">{{ $reportType === 'penjualan' ? 'Barang terjual' : 'Barang dibeli' }}</div>
                <div class="report-metric-value">{{ number_format($report['summary']['kuantitas'], 0, ',', '.') }}</div>
            </article>
        </section>
    @else
        <section class="report-cards" aria-label="Ringkasan pergerakan stok">
            @if($reportType !== 'stok_keluar')
                <article class="report-metric">
                    <div class="report-metric-label">Total stok masuk</div>
                    <div class="report-metric-value">{{ number_format($report['summary']['masuk'], 0, ',', '.') }} unit</div>
                </article>
            @endif
            @if($reportType !== 'stok_masuk')
                <article class="report-metric">
                    <div class="report-metric-label">Total stok keluar</div>
                    <div class="report-metric-value">{{ number_format($report['summary']['keluar'], 0, ',', '.') }} unit</div>
                </article>
            @endif
            <article class="report-metric">
                <div class="report-metric-label">
                    {{ $reportType === 'pergerakan' ? 'Catatan pergerakan' : 'Jumlah catatan' }}
                </div>
                <div class="report-metric-value">{{ number_format($report['summary']['pergerakan'], 0, ',', '.') }}</div>
            </article>
        </section>
    @endif

    <p class="report-note">
        Nota dan faktur yang dibatalkan tidak masuk ke ringkasan transaksi. Riwayat stok tetap menampilkan pergerakan pembalikan sebagai catatan ledger tersendiri; selisih penyesuaian dihitung dari stok sebelum dan sesudah.
    </p>

    @if($reportType === 'penjualan')
        <section class="report-products">
            @foreach([['Produk terlaris', $report['products']], ['Penjualan terendah (produk terjual)', $report['lowestProducts']]] as [$title, $products])
                <article class="card">
                    <div class="card-header"><span class="card-title">{{ $title }}</span></div>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Produk</th><th>Unit</th><th>Nilai penjualan</th></tr></thead>
                            <tbody>
                                @forelse($products as $product)
                                    <tr>
                                        <td>{{ $product->nama_barang }}</td>
                                        <td>{{ number_format($product->jumlah_terjual, 0, ',', '.') }}</td>
                                        <td>Rp {{ number_format($product->nilai_penjualan, 0, ',', '.') }}</td>
                                    </tr>
                                @empty
                                    <tr><td class="report-empty" colspan="3">Belum ada penjualan pada periode ini.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </article>
            @endforeach
        </section>
    @endif

    <section class="card">
        <div class="card-header">
            <span class="card-title">Rincian {{ strtolower($report['title']) }}</span>
            <span class="text-muted">{{ number_format($rows->total(), 0, ',', '.') }} baris</span>
        </div>
        <div class="table-wrap">
            <table class="report-table">
                @if($reportType === 'penjualan')
                    <thead><tr><th>ID Nota</th><th>Tanggal</th><th>Customer</th><th>Jumlah barang</th><th class="text-right">Total penjualan</th></tr></thead>
                    <tbody>
                        @forelse($rows as $row)
                            <tr>
                                <td class="td-mono">{{ $row->id_nota }}</td>
                                <td>{{ \Carbon\Carbon::parse($row->tanggal_nota)->format('d M Y') }}</td>
                                <td>{{ $row->customer?->nama_customer ?? '-' }}</td>
                                <td>{{ number_format($row->jumlah_barang ?? 0, 0, ',', '.') }}</td>
                                <td class="text-right">Rp {{ number_format($row->total_jumlah_nota, 0, ',', '.') }}</td>
                            </tr>
                        @empty
                            <tr><td class="report-empty" colspan="5">Tidak ada transaksi penjualan pada periode ini.</td></tr>
                        @endforelse
                    </tbody>
                @elseif($reportType === 'pembelian')
                    <thead><tr><th>ID Faktur</th><th>No. Faktur</th><th>Tanggal</th><th>Supplier</th><th>Jumlah barang</th><th class="text-right">Total pembelian</th></tr></thead>
                    <tbody>
                        @forelse($rows as $row)
                            <tr>
                                <td class="td-mono">{{ $row->id_faktur }}</td>
                                <td>{{ $row->no_faktur }}</td>
                                <td>{{ \Carbon\Carbon::parse($row->tanggal_faktur)->format('d M Y') }}</td>
                                <td>{{ $row->supplier?->nama_supplier ?? '-' }}</td>
                                <td>{{ number_format($row->jumlah_barang ?? 0, 0, ',', '.') }}</td>
                                <td class="text-right">Rp {{ number_format($row->total_jumlah_faktur, 0, ',', '.') }}</td>
                            </tr>
                        @empty
                            <tr><td class="report-empty" colspan="6">Tidak ada transaksi pembelian pada periode ini.</td></tr>
                        @endforelse
                    </tbody>
                @else
                    <thead><tr><th>Waktu</th><th>Barang</th><th>Jenis</th><th>Perubahan</th><th>Stok sebelum</th><th>Stok sesudah</th><th>Keterangan</th></tr></thead>
                    <tbody>
                        @forelse($rows as $row)
                            @php
                                $perubahan = $row->jenis === 'penyesuaian'
                                    ? (int) $row->stok_sesudah - (int) $row->stok_sebelum
                                    : ($row->jenis === 'keluar' ? -(int) $row->jumlah : (int) $row->jumlah);
                            @endphp
                            <tr>
                                <td>{{ $row->created_at->format('d M Y H:i') }}</td>
                                <td>{{ $row->barang?->nama_barang ?? $row->id_barang }}</td>
                                <td><span class="badge {{ $perubahan < 0 ? 'badge-red' : ($perubahan > 0 ? 'badge-green' : 'badge-muted') }}">{{ ucfirst($row->jenis) }}@if($row->dibalik_dari_id) · Pembalikan @endif</span></td>
                                <td>{{ $perubahan > 0 ? '+' : '' }}{{ number_format($perubahan, 0, ',', '.') }}</td>
                                <td>{{ number_format($row->stok_sebelum, 0, ',', '.') }}</td>
                                <td>{{ number_format($row->stok_sesudah, 0, ',', '.') }}</td>
                                <td class="description-cell">{{ $row->keterangan ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr><td class="report-empty" colspan="7">Tidak ada pergerakan stok pada periode ini.</td></tr>
                        @endforelse
                    </tbody>
                @endif
            </table>
        </div>
        @if($rows->hasPages())
            <nav class="report-pagination" aria-label="Navigasi halaman laporan">
                <span>Halaman {{ $rows->currentPage() }} dari {{ $rows->lastPage() }}</span>
                <div class="d-flex gap-2">
                    @if($rows->previousPageUrl())
                        <a class="btn btn-secondary btn-sm" href="{{ $rows->previousPageUrl() }}">Sebelumnya</a>
                    @endif
                    @if($rows->nextPageUrl())
                        <a class="btn btn-secondary btn-sm" href="{{ $rows->nextPageUrl() }}">Berikutnya</a>
                    @endif
                </div>
            </nav>
        @endif
    </section>
</main>
@endsection
