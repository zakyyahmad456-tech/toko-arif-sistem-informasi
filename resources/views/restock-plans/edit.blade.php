@extends('layouts.app')

@section('title', 'Ubah Draft Restock')

@push('styles')
<style>
    .restock-edit-page { display: grid; gap: 16px; max-width: 960px; }
    .restock-edit-page h1 { color: #e8eaf0; font: 800 22px 'Syne', sans-serif; }
    .restock-edit-page p { color: #858c9e; font-size: 11px; margin-top: 6px; }
    .restock-edit-wrap { overflow-x: auto; }
    .restock-edit-table { min-width: 620px; }
    .restock-edit-quantity { width: 110px; border: 1px solid #343a4b; border-radius: 7px; background: #11141b; color: #e8eaf0; padding: 8px; }
    .restock-edit-footer { display: flex; justify-content: flex-end; gap: 8px; }
</style>
@endpush

@section('content')
<main class="restock-edit-page">
    <header>
        <h1>Ubah Draft RP-{{ str_pad((string) $plan->id, 5, '0', STR_PAD_LEFT) }}</h1>
        <p>Ubah jumlah pembelian. Rekomendasi dan harga beli acuan tersimpan sebagai snapshot; stok tidak berubah.</p>
    </header>

    @if($errors->any())
        <div class="alert alert-danger">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('restock-plans.update', $plan) }}" class="card">
        @csrf
        @method('PUT')
        <div class="restock-edit-wrap">
            <table class="restock-edit-table">
                <thead><tr><th>Produk</th><th>Rekomendasi</th><th>Jumlah pembelian</th></tr></thead>
                <tbody>
                    @foreach($plan->items as $index => $item)
                        <tr>
                            <td>
                                <strong>{{ $item->barang?->nama_barang ?? $item->id_barang }}</strong>
                                <div class="text-muted" style="font-size:10px">{{ $item->id_barang }}</div>
                                <input type="hidden" name="items[{{ $index }}][id]" value="{{ $item->id }}">
                            </td>
                            <td>{{ number_format($item->recommended_quantity, 0, ',', '.') }} unit</td>
                            <td>
                                <input class="restock-edit-quantity" type="number" min="1" step="1"
                                    name="items[{{ $index }}][purchase_quantity]"
                                    value="{{ old('items.' . $index . '.purchase_quantity', $item->purchase_quantity) }}" required>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-body restock-edit-footer">
            <a href="{{ route('restock-plans.show', $plan) }}" class="btn btn-secondary">Kembali</a>
            <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
        </div>
    </form>
</main>
@endsection
