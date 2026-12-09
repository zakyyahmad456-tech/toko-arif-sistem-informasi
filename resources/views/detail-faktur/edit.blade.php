@extends('layouts.app')

@section('title', 'Edit Detail Faktur')

@section('content')
<div class="container mt-4">
    <div class="card">
        <div class="card-header bg-warning text-dark">
            <h4 class="mb-0">Edit Detail Faktur</h4>
        </div>

        <div class="card-body">
            <form action="{{ route('detail-faktur.update', $detailFaktur->id) }}" method="POST">
                @csrf
                @method('PUT')

                <div class="mb-3">
                    <label for="id_faktur" class="form-label">No. Faktur</label>
                    <select name="id_faktur" id="id_faktur"
                            class="form-select @error('id_faktur') is-invalid @enderror"
                            required>
                        <option value="">-- Pilih Faktur --</option>
                        @foreach ($fakturs as $faktur)
                            <option value="{{ $faktur->id_faktur }}"
                                {{ old('id_faktur', $detailFaktur->id_faktur) == $faktur->id_faktur ? 'selected' : '' }}>
                                {{ $faktur->id_faktur }}
                            </option>
                        @endforeach
                    </select>
                    @error('id_faktur')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="id_barang" class="form-label">Barang</label>
                    <select name="id_barang" id="id_barang"
                            class="form-select @error('id_barang') is-invalid @enderror"
                            required>
                        <option value="">-- Pilih Barang --</option>
                        @foreach ($barangs as $barang)
                            <option value="{{ $barang->id_barang }}"
                                {{ old('id_barang', $detailFaktur->id_barang) == $barang->id_barang ? 'selected' : '' }}>
                                {{ $barang->nama_barang }}
                            </option>
                        @endforeach
                    </select>
                    @error('id_barang')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="quantity" class="form-label">Quantity</label>
                    <input type="number" name="quantity" id="quantity"
                           class="form-control @error('quantity') is-invalid @enderror"
                           value="{{ old('quantity', $detailFaktur->quantity) }}"
                           min="1" required>
                    @error('quantity')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="harga_beli" class="form-label">
                        Harga Beli Satuan (Rp)
                    </label>
                    <input type="number" name="harga_beli" id="harga_beli"
                           class="form-control @error('harga_beli') is-invalid @enderror"
                           value="{{ old('harga_beli', $detailFaktur->harga_beli) }}"
                           min="0" step="0.01" required>
                    @error('harga_beli')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror

                    @if ($detailFaktur->harga_beli === null)
                        <small class="text-muted">
                            Harga beli transaksi lama belum tercatat. Silakan isi jika memiliki data yang valid.
                        </small>
                    @endif
                </div>

                <div class="mb-3">
                    <label for="subtotal_preview" class="form-label">
                        Estimasi Subtotal (Rp)
                    </label>
                    <input type="text" id="subtotal_preview"
                           class="form-control" readonly>
                    <small class="text-muted">
                        Subtotal dihitung otomatis dari Quantity × Harga Beli Satuan.
                    </small>
                </div>

                <div class="d-flex justify-content-between">
                    <a href="{{ route('detail-faktur.index') }}"
                       class="btn btn-secondary">Batal</a>

                    <button type="submit" class="btn btn-primary">
                        Update
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const quantity = document.getElementById('quantity');
    const hargaBeli = document.getElementById('harga_beli');
    const subtotal = document.getElementById('subtotal_preview');

    function hitungSubtotal() {
        const qty = parseFloat(quantity.value) || 0;
        const harga = parseFloat(hargaBeli.value) || 0;
        const total = qty * harga;

        subtotal.value = new Intl.NumberFormat('id-ID', {
            style: 'currency',
            currency: 'IDR',
            maximumFractionDigits: 0
        }).format(total);
    }

    quantity.addEventListener('input', hitungSubtotal);
    hargaBeli.addEventListener('input', hitungSubtotal);

    hitungSubtotal();
});
</script>
@endsection
