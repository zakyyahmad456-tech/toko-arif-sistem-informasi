@extends('layouts.app')

@section('title', 'Restock Planning')

@push('styles')
<style>
    .restock-page { display: grid; gap: 18px; }
    .restock-heading { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; }
    .restock-heading h1 { color: #e8eaf0; font: 800 23px/1.2 'Syne', sans-serif; }
    .restock-heading p { color: #858c9e; font-size: 12px; margin-top: 7px; }
    .restock-table-wrap { overflow-x: auto; }
    .restock-table { min-width: 760px; }
    .restock-status { display: inline-block; padding: 4px 9px; border-radius: 20px; font-size: 10px; font-weight: 800; text-transform: uppercase; }
    .restock-status.draft { color: #f5b84f; background: rgba(245,166,35,.13); }
    .restock-status.in_progress { color: #60a5fa; background: rgba(59,130,246,.13); }
    .restock-status.completed { color: #34d399; background: rgba(16,185,129,.13); }
    .restock-status.cancelled { color: #9ca3af; background: rgba(156,163,175,.12); }
    .restock-cost { color: #e8eaf0; font-weight: 700; white-space: nowrap; }
    .restock-cost-note { display: block; color: #858c9e; font-size: 9px; margin-top: 4px; }
    .restock-empty { color: #858c9e; text-align: center; padding: 30px !important; }
    @media (max-width: 700px) {
        .restock-heading { align-items: flex-start; flex-direction: column; }
    }
</style>
@endpush

@section('content')
<main class="restock-page">
    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    <header class="restock-heading">
        <div>
            <h1>Restock Planning</h1>
            <p>Kelola draft kebutuhan pembelian berdasarkan rekomendasi persediaan.</p>
        </div>
        <a href="{{ route('restock-plans.create') }}" class="btn btn-primary">+ Buat Rencana</a>
    </header>

    <section class="card">
        <div class="card-header">
            <span class="card-title">Daftar Rencana Pembelian</span>
        </div>
        <div class="restock-table-wrap">
            <table class="restock-table">
                <thead>
                    <tr>
                        <th>Rencana</th>
                        <th>Tanggal dibuat</th>
                        <th>Periode acuan</th>
                        <th>Produk</th>
                        <th>Status</th>
                        <th>Estimasi biaya</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($plans as $plan)
                        <tr>
                            <td class="td-mono">RP-{{ str_pad((string) $plan->id, 5, '0', STR_PAD_LEFT) }}</td>
                            <td>{{ $plan->created_at?->format('d M Y H:i') }}</td>
                            <td>{{ str_replace('_', ' ', $plan->periode_analisis) }}</td>
                            <td>{{ number_format($plan->items_count, 0, ',', '.') }}</td>
                            <td><span class="restock-status {{ $plan->status }}">{{ ucfirst(str_replace('_', ' ', $plan->status)) }}</span></td>
                            <td>
                                @if($plan->estimasi_biaya['status'] === 'unavailable')
                                    <span class="restock-cost-note">Belum tersedia</span>
                                @else
                                    <span class="restock-cost">Rp {{ number_format($plan->estimasi_biaya['total'], 0, ',', '.') }}</span>
                                    <span class="restock-cost-note">
                                        {{ $plan->estimasi_biaya['status'] === 'complete' ? 'Estimasi lengkap' : 'Estimasi parsial' }}
                                    </span>
                                @endif
                            </td>
                            <td><a href="{{ route('restock-plans.show', $plan) }}" class="btn btn-secondary btn-sm">Detail</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="restock-empty">Belum ada rencana pembelian tersimpan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($plans->hasPages())
            <div style="padding:14px 18px">{{ $plans->links() }}</div>
        @endif
    </section>
</main>
@endsection
