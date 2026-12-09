@extends('layouts.app')
@section('title', 'Nota Penjualan')

@section('topbar-actions')
    <a href="{{ route('nota.create') }}" class="btn btn-primary">
        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
        Buat Nota
    </a>
@endsection

@section('content')
<div class="card">
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>ID Nota</th>
                    <th>Tanggal</th>
                    <th>Customer</th>
                    <th>Pegawai</th>
                    <th>Tanda Terima</th>
                    <th class="text-right">Total</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse($notas as $n)
                <tr>
                    <td><span class="badge badge-green font-mono">{{ $n->id_nota }}</span></td>
                    <td>{{ \Carbon\Carbon::parse($n->tanggal_nota)->format('d M Y') }}</td>
                    <td>{{ $n->customer->nama_customer ?? '-' }}</td>
                    <td>{{ $n->pegawai->nama_pegawai ?? '-' }}</td>
                    <td>{{ $n->tanda_terima ?? '-' }}</td>
                    <td class="text-right"><strong>Rp {{ number_format($n->total_jumlah_nota, 0, ',', '.') }}</strong></td>
                    <td>
                        <div class="flex gap-2">
                            <a href="{{ route('nota.show', $n) }}" class="btn btn-secondary btn-sm">Detail</a>
                            @unless($n->isLocked())
                            <a href="{{ route('nota.edit', $n) }}" class="btn btn-secondary btn-sm">Edit</a>
                            @endunless
                            <a href="{{ route('nota.print', $n) }}" target="_blank" class="btn btn-primary btn-sm">Cetak</a>
                            @unless($n->isLocked())
                            <form action="{{ route('nota.destroy', $n) }}" method="POST" onsubmit="return confirm('Batalkan nota ini? Stok akan disesuaikan dan histori tetap tersimpan.')">
                                @csrf @method('DELETE')
                                <button class="btn btn-danger btn-sm">Batalkan</button>
                            </form>
                            @else
                            <span class="badge" style="background:rgba(107,114,128,0.15);color:#9ca3af;border:1px solid rgba(107,114,128,0.3)">🔒</span>
                            @endunless
                        </div>
                    </td>
                </tr>
                @empty
                <tr><td colspan="7" style="text-align:center;padding:32px;" class="text-muted">Belum ada nota penjualan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection