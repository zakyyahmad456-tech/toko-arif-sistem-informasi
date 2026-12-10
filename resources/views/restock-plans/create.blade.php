@extends('layouts.app')

@section('title', 'Buat Rencana Restock')

@push('styles')
<style>
    .restock-form-page { display: grid; gap: 17px; }
    .restock-form-heading h1 { color: #e8eaf0; font: 800 22px/1.2 'Syne', sans-serif; }
    .restock-form-heading p { color: #858c9e; font-size: 11px; margin-top: 6px; }
    .restock-controls { display: flex; justify-content: space-between; align-items: flex-end; gap: 14px; }
    .restock-period { display: flex; align-items: flex-end; gap: 8px; }
    .restock-period label { display: block; color: #858c9e; font-size: 10px; font-weight: 700; margin-bottom: 5px; }
    .restock-period select { min-width: 150px; border: 1px solid #2e3447; border-radius: 8px; background: #1a1e28; color: #e8eaf0; padding: 9px 11px; font: inherit; font-size: 11px; }
    .restock-period button { border: 0; border-radius: 8px; background: #f5a623; color: #17191f; padding: 10px 13px; font: inherit; font-size: 11px; font-weight: 800; cursor: pointer; }
    .restock-period-label { color: #858c9e; font-size: 10px; }
    .restock-candidate-wrap { overflow-x: auto; }
    .restock-candidate-table { min-width: 1060px; font-size: 11px; }
    .restock-candidate-table th { padding: 10px 11px; font-size: 9px; }
    .restock-candidate-table td { padding: 10px 11px; font-size: 10px; }
    .restock-group-row td { color: #f5b84f; background: rgba(245,166,35,.055); font-size: 10px; font-weight: 800; letter-spacing: .04em; }
    .restock-item-name { color: #e8eaf0; font-weight: 700; }
    .restock-item-sub { color: #81899b; font-size: 9px; margin-top: 3px; }
    .restock-edit-qty { width: 90px; border: 1px solid #343a4b; border-radius: 7px; background: #11141b; color: #e8eaf0; padding: 7px 8px; }
    .restock-pick { accent-color: #f5a623; width: 15px; height: 15px; }
    .restock-cost-total { display: flex; justify-content: space-between; align-items: center; gap: 12px; border-top: 1px solid #252a38; padding: 14px 17px; color: #9299aa; font-size: 11px; }
    .restock-cost-total strong { color: #f5b84f; font: 800 16px 'Syne', sans-serif; }
    .restock-empty { color: #9299aa; padding: 28px !important; text-align: center; }
    .restock-form-footer { display: flex; justify-content: flex-end; gap: 8px; }
    @media (max-width: 720px) {
        .restock-controls { align-items: flex-start; flex-direction: column; }
        .restock-period { width: 100%; }
        .restock-period > div { flex: 1; }
        .restock-period select { width: 100%; min-width: 0; }
        .restock-cost-total { align-items: flex-start; flex-direction: column; }
        .restock-form-footer { justify-content: stretch; }
        .restock-form-footer > * { flex: 1; justify-content: center; }
    }
</style>
@endpush

@section('content')
<main class="restock-form-page">
    <header class="restock-form-heading">
        <h1>Buat Draft Rencana Pembelian</h1>
        <p>Draft hanya menjadi acuan pembelian. Penyimpanan draft tidak mengubah stok dan tidak membuat faktur.</p>
    </header>

    @if($errors->any())
        <div class="alert alert-danger">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <section class="card">
        <div class="card-header">
            <span class="card-title">Produk dengan Rekomendasi Restock</span>
            <span class="text-muted" style="font-size:10px">{{ $tanggalMulai }} s.d. {{ $tanggalSelesai }} · {{ $jumlahHari }} hari</span>
        </div>
        <div class="card-body">
            <div class="restock-controls">
                <form class="restock-period" method="GET" action="{{ route('restock-plans.create') }}">
                    <div>
                        <label for="periode">Periode dasar rekomendasi</label>
                        <select id="periode" name="periode">
                            @foreach($periodeOptions as $key => $label)
                                <option value="{{ $key }}" @selected($periode === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit">Perbarui daftar</button>
                </form>
                <div class="restock-period-label">Perhitungan sama dengan Analisis Persediaan · target 7 hari + stok minimum</div>
            </div>
        </div>

        @if($candidates->isNotEmpty())
            @php
                $oldItems = collect(old('items', []))
                    ->filter(fn ($item) => is_array($item) && isset($item['id_barang']))
                    ->keyBy('id_barang');
                $candidateIndex = 0;
            @endphp
            <form method="POST" action="{{ route('restock-plans.store') }}" id="restock-plan-form">
                @csrf
                <input type="hidden" name="periode_analisis" value="{{ old('periode_analisis', $periode) }}">
                <div class="restock-candidate-wrap">
                    <table class="restock-candidate-table">
                        <thead>
                            <tr>
                                <th>Pilih</th>
                                <th>Produk</th>
                                <th>Stok / Minimum</th>
                                <th>Rekomendasi</th>
                                <th>Jumlah rencana</th>
                                <th>Harga beli terakhir</th>
                                <th>Estimasi subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($candidates->groupBy(fn ($candidate) => $candidate['id_supplier'] ?? '__unassigned') as $supplierGroup => $group)
                                <tr class="restock-group-row">
                                    <td colspan="7">
                                        Supplier riwayat terakhir:
                                        {{ $group->first()['supplier_name'] ?? 'Belum Ditentukan' }}
                                    </td>
                                </tr>
                                @foreach($group as $candidate)
                                    @php
                                        $productId = $candidate['barang']->id_barang;
                                        $oldItem = $oldItems->get($productId);
                                        $checked = $oldItem !== null;
                                        $quantity = $oldItem['quantity'] ?? $candidate['recommended_quantity'];
                                    @endphp
                                    <tr class="restock-candidate-row"
                                        data-price="{{ $candidate['harga_beli'] === null ? '' : number_format($candidate['harga_beli'], 2, '.', '') }}">
                                        <td>
                                            <input type="checkbox" class="restock-pick" data-pick @checked($checked) aria-label="Pilih {{ $candidate['barang']->nama_barang }}">
                                            <input type="hidden" name="items[{{ $candidateIndex }}][id_barang]" value="{{ $productId }}" data-product-id @disabled(! $checked)>
                                        </td>
                                        <td>
                                            <div class="restock-item-name">{{ $candidate['barang']->nama_barang }}</div>
                                            <div class="restock-item-sub">{{ $productId }} · {{ $candidate['supplier_name'] ?? 'Belum Ditentukan' }}</div>
                                        </td>
                                        <td>{{ number_format($candidate['barang']->stok, 0, ',', '.') }} / {{ number_format($candidate['barang']->stok_minimum, 0, ',', '.') }} {{ $candidate['barang']->satuan }}</td>
                                        <td>
                                            <strong>{{ number_format($candidate['recommended_quantity'], 0, ',', '.') }} unit</strong>
                                            <div class="restock-item-sub">{{ number_format($candidate['rata_rata_harian'], 2, ',', '.') }} unit/hari</div>
                                        </td>
                                        <td>
                                            <input type="number" class="restock-edit-qty" name="items[{{ $candidateIndex }}][quantity]"
                                                value="{{ $quantity }}" min="1" step="1" data-quantity @disabled(! $checked)>
                                        </td>
                                        <td>
                                            @if($candidate['harga_beli'] !== null)
                                                Rp {{ number_format($candidate['harga_beli'], 0, ',', '.') }}
                                                <div class="restock-item-sub">Faktur {{ $candidate['source_faktur_id'] }} · {{ $candidate['tanggal_sumber_harga'] }}</div>
                                            @else
                                                <span class="text-muted">Belum tersedia</span>
                                            @endif
                                        </td>
                                        <td data-subtotal>
                                            @if($candidate['harga_beli'] !== null)
                                                Rp {{ number_format($candidate['harga_beli'] * $quantity, 0, ',', '.') }}
                                            @else
                                                <span class="text-muted">Belum tersedia</span>
                                            @endif
                                        </td>
                                    </tr>
                                    @php $candidateIndex++; @endphp
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="restock-cost-total">
                    <div>
                        <div id="estimate-label">Estimasi untuk produk yang dipilih</div>
                        <small class="text-muted">Harga hanya memakai harga beli tercatat; harga kosong tidak digantikan harga jual.</small>
                    </div>
                    <strong id="estimate-total">Pilih produk</strong>
                </div>
                <div class="card-body restock-form-footer">
                    <a href="{{ route('restock-plans.index') }}" class="btn btn-secondary">Kembali</a>
                    <button type="submit" class="btn btn-primary">Simpan sebagai Draft</button>
                </div>
            </form>
        @else
            <div class="restock-empty">
                Tidak ada produk terverifikasi yang membutuhkan restock pada periode ini.
                Produk yang belum diverifikasi tidak dimasukkan otomatis.
            </div>
            <div class="card-body" style="text-align:right">
                <a href="{{ route('restock-plans.index') }}" class="btn btn-secondary">Kembali</a>
            </div>
        @endif
    </section>
</main>
@endsection

@push('scripts')
@if($candidates->isNotEmpty())
<script>
document.addEventListener('DOMContentLoaded', function () {
    const rows = [...document.querySelectorAll('.restock-candidate-row')];
    const total = document.getElementById('estimate-total');
    const label = document.getElementById('estimate-label');

    function updateEstimate() {
        let selected = 0;
        let priced = 0;
        let subtotal = 0;

        rows.forEach(row => {
            const checkbox = row.querySelector('[data-pick]');
            const id = row.querySelector('[data-product-id]');
            const quantity = row.querySelector('[data-quantity]');
            const unitCostValue = row.dataset.price;

            id.disabled = !checkbox.checked;
            quantity.disabled = !checkbox.checked;
            if (!checkbox.checked) return;

            selected++;
            if (unitCostValue !== '') {
                const lineTotal = Number(unitCostValue) * Number(quantity.value || 0);
                subtotal += lineTotal;
                priced++;
                row.querySelector('[data-subtotal]').textContent =
                    'Rp ' + lineTotal.toLocaleString('id-ID', { maximumFractionDigits: 0 });
            }
        });

        if (selected === 0) {
            label.textContent = 'Estimasi untuk produk yang dipilih';
            total.textContent = 'Pilih produk';
            return;
        }

        label.textContent = priced === selected
            ? 'Estimasi lengkap'
            : priced > 0
                ? `Estimasi parsial · ${priced} dari ${selected} produk memiliki harga`
                : 'Estimasi belum tersedia';
        total.textContent = priced > 0
            ? 'Rp ' + subtotal.toLocaleString('id-ID', { maximumFractionDigits: 0 })
            : 'Belum tersedia';
    }

    rows.forEach(row => {
        row.querySelector('[data-pick]').addEventListener('change', updateEstimate);
        row.querySelector('[data-quantity]').addEventListener('input', updateEstimate);
    });

    updateEstimate();
});
</script>
@endif
@endpush
