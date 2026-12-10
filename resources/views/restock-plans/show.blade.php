@extends('layouts.app')

@section('title', 'Detail Rencana Restock')

@push('styles')
<style>
    .plan-detail { display: grid; gap: 16px; max-width: 1180px; }
    .plan-heading { display: flex; justify-content: space-between; align-items: flex-start; gap: 14px; }
    .plan-heading h1 { color: #e8eaf0; font: 800 22px/1.2 'Syne', sans-serif; }
    .plan-heading p { color: #858c9e; font-size: 11px; margin-top: 6px; }
    .plan-actions { display: flex; flex-wrap: wrap; gap: 7px; }
    .plan-summary { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
    .plan-summary-card { border: 1px solid #252a38; border-radius: 10px; background: #171a23; padding: 13px 15px; }
    .plan-summary-label { color: #858c9e; font-size: 10px; }
    .plan-summary-value { color: #e8eaf0; font: 800 15px 'Syne', sans-serif; margin-top: 6px; }
    .plan-table-wrap { overflow-x: auto; }
    .plan-table { min-width: 800px; }
    .plan-supplier-row td { color: #f5b84f; background: rgba(245,166,35,.055); font-size: 10px; font-weight: 800; }
    .plan-product { color: #e8eaf0; font-weight: 700; }
    .plan-meta { color: #858c9e; font-size: 9px; margin-top: 4px; }
    .plan-estimate { color: #e8eaf0; font-weight: 700; white-space: nowrap; }
    .plan-note { color: #a9a08c; background: rgba(245,166,35,.06); border: 1px solid rgba(245,166,35,.16); border-radius: 9px; padding: 11px 13px; font-size: 10px; line-height: 1.6; }
    .plan-state { display: inline-block; border-radius: 20px; padding: 4px 9px; color: #f5b84f; background: rgba(245,166,35,.13); font-size: 10px; font-weight: 800; text-transform: uppercase; }
    @media (max-width: 850px) {
        .plan-heading { flex-direction: column; }
        .plan-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
</style>
@endpush

@section('content')
<main class="plan-detail">
    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    <header class="plan-heading">
        <div>
            <h1>Rencana RP-{{ str_pad((string) $plan->id, 5, '0', STR_PAD_LEFT) }}</h1>
            <p>Dibuat {{ $plan->created_at?->format('d M Y H:i') }} oleh {{ $plan->creator?->name ?? 'Admin' }}</p>
        </div>
        <div class="plan-actions">
            @if($plan->status === 'draft')
                <a href="{{ route('restock-plans.edit', $plan) }}" class="btn btn-secondary btn-sm">Ubah Draft</a>
                <form method="POST" action="{{ route('restock-plans.cancel', $plan) }}"
                    onsubmit="return confirm('Batalkan draft rencana ini? Stok dan faktur tidak akan berubah.')">
                    @csrf
                    @method('PATCH')
                    <button type="submit" class="btn btn-danger btn-sm">Batalkan Draft</button>
                </form>
            @endif
            <a href="{{ route('restock-plans.index') }}" class="btn btn-secondary btn-sm">Kembali</a>
        </div>
    </header>

    <section class="plan-summary" aria-label="Ringkasan rencana">
        <div class="plan-summary-card">
            <div class="plan-summary-label">Status</div>
            <div class="plan-summary-value"><span class="plan-state">{{ ucfirst(str_replace('_', ' ', $plan->status)) }}</span></div>
        </div>
        <div class="plan-summary-card">
            <div class="plan-summary-label">Periode acuan</div>
            <div class="plan-summary-value">{{ str_replace('_', ' ', $plan->periode_analisis) }}</div>
        </div>
        <div class="plan-summary-card">
            <div class="plan-summary-label">Jumlah produk</div>
            <div class="plan-summary-value">{{ number_format($plan->items->count(), 0, ',', '.') }}</div>
        </div>
        <div class="plan-summary-card">
            <div class="plan-summary-label">
                {{ $costSummary['status'] === 'complete' ? 'Estimasi biaya lengkap' : ($costSummary['status'] === 'partial' ? 'Estimasi biaya parsial' : 'Estimasi biaya') }}
            </div>
            <div class="plan-summary-value">
                {{ $costSummary['status'] === 'unavailable' ? 'Belum tersedia' : 'Rp ' . number_format($costSummary['total'], 0, ',', '.') }}
            </div>
            @if($costSummary['status'] === 'partial')
                <div class="plan-meta">{{ $costSummary['known_count'] }} dari {{ $costSummary['item_count'] }} produk memiliki harga beli</div>
            @endif
        </div>
    </section>

    <div class="plan-note">
        Rencana ini hanya acuan. Faktur pembelian tersimpan sebagai draft dan tidak mengubah stok; stok bertambah setelah Admin mengonfirmasi faktur. Estimasi memakai snapshot harga beli terakhir yang tercatat; harga kosong tidak digantikan harga jual.
    </div>

    @php $supplierGroups = $plan->items->groupBy(fn ($item) => $item->id_supplier ?? '__unassigned'); @endphp
    @foreach($supplierGroups as $supplierGroup => $items)
        <section class="card">
            <div class="card-header">
                <span class="card-title">Supplier: {{ $items->first()->supplier_name ?? 'Belum Ditentukan' }}</span>
                @if(in_array($plan->status, ['draft', 'in_progress'], true))
                    @php $purchaseFormId = 'purchase-' . $plan->id . '-' . $loop->index; @endphp
                    <form id="{{ $purchaseFormId }}" method="GET" action="{{ route('faktur.create') }}">
                        <input type="hidden" name="restock_plan_id" value="{{ $plan->id }}">
                        <input type="hidden" name="items_selected" value="1">
                        <input type="hidden" name="supplier_group"
                            value="{{ $supplierGroup === '__unassigned' ? 'unassigned' : $supplierGroup }}">
                    </form>
                    <button type="submit" form="{{ $purchaseFormId }}" class="btn btn-primary btn-sm"
                        {{ collect($eligiblePlanItemIds)->intersect($items->pluck('id'))->isEmpty() ? 'disabled' : '' }}>
                        Buat Draft Pembelian dari Pilihan
                    </button>
                @endif
            </div>
            <div class="plan-table-wrap">
                <table class="plan-table">
                    <thead>
                        <tr>
                            @if(in_array($plan->status, ['draft', 'in_progress'], true))
                                <th>Pilih</th>
                            @endif
                            <th>Produk</th>
                            <th>Rekomendasi</th>
                            <th>Jumlah rencana</th>
                            <th>Harga beli acuan</th>
                            <th>Subtotal estimasi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($items as $item)
                            <tr>
                                @if(in_array($plan->status, ['draft', 'in_progress'], true))
                                    <td>
                                        @if(in_array($item->id, $eligiblePlanItemIds, true))
                                            <input type="checkbox" name="items[]" form="{{ $purchaseFormId }}"
                                                value="{{ $item->id }}" checked aria-label="Pilih {{ $item->barang?->nama_barang ?? $item->id_barang }}">
                                        @else
                                            <span class="plan-meta">Sudah diproses</span>
                                        @endif
                                    </td>
                                @endif
                                <td>
                                    <div class="plan-product">{{ $item->barang?->nama_barang ?? $item->id_barang }}</div>
                                    <div class="plan-meta">{{ $item->id_barang }}</div>
                                </td>
                                <td>{{ number_format($item->recommended_quantity, 0, ',', '.') }} unit</td>
                                <td>{{ number_format($item->purchase_quantity, 0, ',', '.') }} unit</td>
                                <td>
                                    @if($item->harga_beli_estimasi !== null)
                                        Rp {{ number_format($item->harga_beli_estimasi, 0, ',', '.') }}
                                        <div class="plan-meta">
                                            Faktur {{ $item->source_faktur_id ?? '—' }} ·
                                            {{ $item->tanggal_sumber_harga?->format('d M Y') ?? 'tanggal tidak tersedia' }}
                                        </div>
                                    @else
                                        <span class="text-muted">Belum tersedia</span>
                                    @endif
                                </td>
                                <td class="plan-estimate">
                                    @if($item->harga_beli_estimasi !== null)
                                        Rp {{ number_format((float) $item->harga_beli_estimasi * $item->purchase_quantity, 0, ',', '.') }}
                                    @else
                                        <span class="text-muted">Belum tersedia</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach

    @if($purchaseHistory->isNotEmpty())
        <section class="card">
            <div class="card-header"><span class="card-title">Riwayat Pembelian dari Rencana</span></div>
            <div class="plan-table-wrap">
                <table class="plan-table">
                    <thead>
                        <tr><th>Faktur</th><th>No. Faktur</th><th>Supplier</th><th>Status</th><th>Tanggal</th><th>Produk</th></tr>
                    </thead>
                    <tbody>
                        @foreach($purchaseHistory as $faktur)
                            <tr>
                                <td>
                                    @if($faktur->trashed())
                                        {{ $faktur->id_faktur }}
                                    @else
                                        <a href="{{ route('faktur.show', $faktur) }}">{{ $faktur->id_faktur }}</a>
                                    @endif
                                </td>
                                <td>{{ $faktur->no_faktur }}</td>
                                <td>{{ $faktur->supplier?->nama_supplier ?? '—' }}</td>
                                <td>{{ $faktur->status === 'cancelled' || $faktur->trashed() ? 'Dibatalkan' : ($faktur->status === 'confirmed' ? 'Dikonfirmasi' : 'Draft') }}</td>
                                <td>{{ \Carbon\Carbon::parse($faktur->tanggal_faktur)->format('d M Y') }}</td>
                                <td>
                                    @foreach($faktur->detailFaktur as $detail)
                                        {{ $detail->barang?->nama_barang ?? $detail->id_barang }} ({{ number_format($detail->quantity, 0, ',', '.') }})@if(!$loop->last), @endif
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</main>
@endsection
