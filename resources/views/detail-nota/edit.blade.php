@extends('layouts.app')

@section('title', 'Edit Detail Nota')

@section('content')
<div class="container mt-4">
    <div class="card">
        <div class="card-header bg-warning text-dark">
            <h4 class="mb-0">Edit Detail Nota</h4>
        </div>

        <div class="card-body">
            <form action="{{ route('detail-nota.update', $detailNota->id) }}" method="POST">
                @csrf
                @method('PUT')

                <div class="mb-3">
                    <label for="id_nota" class="form-label">No. Nota</label>
                    <select name="id_nota" id="id_nota"
                            class="form-select @error('id_nota') is-invalid @enderror"
                            required>
                        <option value="">-- Pilih Nota --</option>
                        @foreach ($notas as $nota)
                            <option value="{{ $nota->id_nota }}"
                                {{ old('id_nota', $detailNota->id_nota) == $nota->id_nota ? 'selected' : '' }}>
                                {{ $nota->id_nota }}
                            </option>
                        @endforeach
                    </select>
                    @error('id_nota')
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
                                    data-harga="{{ $barang->harga }}"
                                {{ old('id_barang', $detailNota->id_barang) == $barang->id_barang ? 'selected' : '' }}>
                                {{ $barang->nama_barang }}
                            </option>
                        @endforeach
                    </select>
                    @error('id_barang')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="banyaknya" class="form-label">Banyaknya</label>
                    <input type="number" name="banyaknya" id="banyaknya"
                           class="form-control @error('banyaknya') is-invalid @enderror"
                           value="{{ old('banyaknya', $detailNota->banyaknya) }}"
                           min="1" required>
                    @error('banyaknya')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="diskon" class="form-label">Diskon (%)</label>
                    <input type="number" name="diskon" id="diskon"
                           class="form-control @error('diskon') is-invalid @enderror"
                           value="{{ old('diskon', $detailNota->diskon ?? 0) }}"
                           min="0" max="100" step="0.01">
                    @error('diskon')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="harga_preview" class="form-label">
                        Harga Jual Satuan (Rp)
                    </label>
                    <input type="text" id="harga_preview"
                           class="form-control" readonly>
                </div>

                <div class="mb-3">
                    <label for="subtotal_preview" class="form-label">
                        Estimasi Subtotal (Rp)
                    </label>
                    <input type="text" id="subtotal_preview"
                           class="form-control" readonly>
                    <small class="text-muted">
                        Subtotal dihitung dari harga jual × quantity setelah diskon.
                    </small>
                </div>

                <div class="d-flex justify-content-between">
                    <a href="{{ route('detail-nota.index') }}"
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
    const barang = document.getElementById('id_barang');
    const quantity = document.getElementById('banyaknya');
    const diskon = document.getElementById('diskon');
    const hargaPreview = document.getElementById('harga_preview');
    const subtotalPreview = document.getElementById('subtotal_preview');

    const rupiah = new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0
    });

    function hitungSubtotal() {
        const option = barang.options[barang.selectedIndex];
        const harga = parseFloat(option?.dataset.harga) || 0;
        const qty = parseInt(quantity.value) || 0;
        const potongan = parseFloat(diskon.value) || 0;

        const total = harga * qty * (1 - potongan / 100);

        hargaPreview.value = rupiah.format(harga);
        subtotalPreview.value = rupiah.format(total);
    }

    barang.addEventListener('change', hitungSubtotal);
    quantity.addEventListener('input', hitungSubtotal);
    diskon.addEventListener('input', hitungSubtotal);

    hitungSubtotal();
});
</script>
@endsection
