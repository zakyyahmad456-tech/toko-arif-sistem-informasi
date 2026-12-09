@extends('layouts.app')
@section('title', 'Manajemen Stok')

@section('content')

<div class="card">
    <div style="padding:20px;">
        <h3 style="margin-bottom:8px;">Manajemen Persediaan</h3>
        <p class="text-muted">
            Kelola jumlah stok dan batas minimum persediaan barang.
            Stok yang belum diverifikasi tidak digunakan untuk analisis restock.
        </p>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>ID Barang</th>
                    <th>Nama Barang</th>
                    <th>Stok Saat Ini</th>
                    <th>Status</th>
                    <th>Stok Minimum</th>
                    <th>Pengaturan Stok</th>
                </tr>
            </thead>

            <tbody>
                @forelse($barangs as $b)
                <tr>
                    <td>
                        <span class="badge badge-blue font-mono">
                            {{ $b->id_barang }}
                        </span>
                    </td>

                    <td>
                        <strong>{{ $b->nama_barang }}</strong>
                    </td>

                    <td>
                        @if($b->stok_terverifikasi)
                            <strong>{{ $b->stok }}</strong>
                            {{ $b->satuan }}
                        @else
                            <span class="text-muted">Belum diketahui</span>
                        @endif
                    </td>

                    <td>
                        @if(!$b->stok_terverifikasi)
                            <span class="badge badge-gold">
                                Belum Diinput
                            </span>
                        @elseif($b->stok == 0)
                            <span class="badge badge-red">
                                Stok Habis
                            </span>
                        @elseif($b->stok <= $b->stok_minimum)
                            <span class="badge badge-gold">
                                Stok Menipis
                            </span>
                        @else
                            <span class="badge badge-green">
                                Stok Aman
                            </span>
                        @endif
                    </td>

                    <td>
                        {{ $b->stok_minimum }} {{ $b->satuan }}
                    </td>

                    <td>
                        <form action="{{ route('stok.update', $b->id_barang) }}"
                              method="POST"
                              style="min-width:190px;">

                            @csrf
                            @method('PUT')

                            <div style="margin-bottom:8px;">
                                <label>Jumlah Stok</label>
                                <input type="number"
                                       name="stok"
                                       min="0"
                                       required
                                       value="{{ $b->stok }}">
                            </div>

                            <div style="margin-bottom:8px;">
                                <label>Stok Minimum</label>
                                <input type="number"
                                       name="stok_minimum"
                                       min="0"
                                       required
                                       value="{{ $b->stok_minimum }}">
                            </div>

                            <button type="submit"
                                    class="btn btn-primary btn-sm">
                                Simpan Stok
                            </button>
                        </form>
                    </td>
                </tr>

                @empty
                <tr>
                    <td colspan="6"
                        style="text-align:center;padding:32px;"
                        class="text-muted">
                        Belum ada data barang.
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="pagination">
        @foreach($barangs->links()->elements[0] as $page => $url)
            <a href="{{ $url }}"
               class="page-link {{ $barangs->currentPage() == $page ? 'active' : '' }}">
                {{ $page }}
            </a>
        @endforeach
    </div>
</div>

@endsection
