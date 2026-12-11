@extends('layouts.app')
@section('title', 'Stock Opname')

@section('content')
<div class="card">
    <div style="padding:20px; display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap;">
        <div>
            <h3 style="margin-bottom:8px;">Stock Opname</h3>
            <p class="text-muted">Catat jumlah fisik, tinjau selisih, lalu konfirmasi untuk menyesuaikan stok.</p>
        </div>
        <form action="{{ route('stock-opname.store') }}" method="POST">
            @csrf
            <button type="submit" class="btn btn-primary">Buat Sesi Stock Opname</button>
        </form>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Sesi</th>
                    <th>Status</th>
                    <th>Jumlah Barang</th>
                    <th>Dibuat Oleh</th>
                    <th>Dibuat Pada</th>
                    <th>Dikonfirmasi Oleh</th>
                    <th>Waktu Konfirmasi</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse($opnames as $opname)
                    <tr>
                        <td>#{{ $opname->id }}</td>
                        <td>
                            <span class="badge {{ $opname->status === 'confirmed' ? 'badge-green' : 'badge-gold' }}">
                                {{ $opname->status === 'confirmed' ? 'Dikonfirmasi' : 'Draft' }}
                            </span>
                        </td>
                        <td>{{ $opname->items_count }}</td>
                        <td>{{ $opname->creator?->name ?? '-' }}</td>
                        <td>{{ $opname->created_at?->format('d-m-Y H:i') ?? '-' }}</td>
                        <td>{{ $opname->confirmer?->name ?? '-' }}</td>
                        <td>{{ $opname->confirmed_at?->format('d-m-Y H:i') ?? '-' }}</td>
                        <td>
                            <a href="{{ route('stock-opname.show', $opname) }}" class="btn btn-primary btn-sm">Detail</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" style="text-align:center;padding:32px;" class="text-muted">
                            Belum ada sesi Stock Opname.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="pagination">
        {{ $opnames->links() }}
    </div>
</div>
@endsection
