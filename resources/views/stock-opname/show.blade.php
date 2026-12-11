@extends('layouts.app')
@section('title', 'Detail Stock Opname')

@section('content')
<div class="card">
    <div style="padding:20px;">
        <a href="{{ route('stock-opname.index') }}" class="btn btn-secondary btn-sm">Kembali</a>
        <h3 style="margin:16px 0 8px;">Stock Opname #{{ $stockOpname->id }}</h3>
        <p class="text-muted">
            Dibuat oleh {{ $stockOpname->creator?->name ?? '-' }}
            pada {{ $stockOpname->created_at?->format('d-m-Y H:i') ?? '-' }}.
        </p>
        @if($stockOpname->status === 'confirmed')
            <p class="text-muted">
                Dikonfirmasi oleh {{ $stockOpname->confirmer?->name ?? '-' }}
                pada {{ $stockOpname->confirmed_at?->format('d-m-Y H:i') ?? '-' }}.
            </p>
        @else
            <p class="text-muted">
                Stok sistem adalah snapshot saat sesi dibuat. Jika stok berubah sebelum konfirmasi, sesi ini ditolak dan perlu dibuat ulang.
            </p>
        @endif
    </div>

    @if($stockOpname->status === 'draft')
        <form action="{{ route('stock-opname.update', $stockOpname) }}" method="POST">
            @csrf
            @method('PUT')
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>ID Barang</th>
                            <th>Nama Barang</th>
                            <th>Stok Sistem</th>
                            <th>Stok Fisik</th>
                            <th>Selisih</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($stockOpname->items as $index => $item)
                            <tr>
                                <td>{{ $item->id_barang }}</td>
                                <td>{{ $item->barang?->nama_barang ?? '-' }}</td>
                                <td>{{ $item->stok_sistem }} {{ $item->barang?->satuan }}</td>
                                <td>
                                    <input type="hidden" name="items[{{ $index }}][id]" value="{{ $item->id }}">
                                    <input
                                        type="number"
                                        name="items[{{ $index }}][stok_fisik]"
                                        min="0"
                                        max="2147483647"
                                        required
                                        value="{{ old('items.'.$index.'.stok_fisik', $item->stok_fisik) }}"
                                        style="max-width:160px;"
                                    >
                                </td>
                                <td>
                                    @if($item->stok_fisik !== null)
                                        @php($selisih = (int) $item->stok_fisik - (int) $item->stok_sistem)
                                        {{ $selisih > 0 ? '+' : '' }}{{ $selisih }}
                                    @else
                                        Belum dihitung
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" style="text-align:center;padding:32px;" class="text-muted">
                                    Sesi ini tidak memiliki barang.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div style="padding:20px;">
                <button type="submit" class="btn btn-primary">Simpan &amp; Tinjau Hasil</button>
            </div>
        </form>

        @if($allPhysicalEntered)
            <div style="padding:0 20px 20px;">
                <p>Periksa stok sistem, stok fisik, dan selisih di atas sebelum mengonfirmasi.</p>
                <form action="{{ route('stock-opname.confirm', $stockOpname) }}" method="POST">
                    @csrf
                    <button type="submit" class="btn btn-primary">Konfirmasi dan Sesuaikan Stok</button>
                </form>
            </div>
        @endif
    @else
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>ID Barang</th>
                        <th>Nama Barang</th>
                        <th>Stok Sistem</th>
                        <th>Stok Sebelum</th>
                        <th>Stok Sesudah</th>
                        <th>Selisih</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($stockOpname->items as $item)
                        <tr>
                            <td>{{ $item->id_barang }}</td>
                            <td>{{ $item->barang?->nama_barang ?? '-' }}</td>
                            <td>{{ $item->stok_sistem }} {{ $item->barang?->satuan }}</td>
                            <td>{{ $item->stok_sebelum }}</td>
                            <td>{{ $item->stok_sesudah }}</td>
                            <td>{{ $item->selisih > 0 ? '+' : '' }}{{ $item->selisih }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
