@extends('layouts.app')
@section('title', 'Buat Faktur Pembelian')

@push('styles')
<style>
    @media (max-width: 760px) {
        form[action="{{ route('faktur.store') }}"] > div { grid-template-columns: minmax(0, 1fr) !important; }
        form[action="{{ route('faktur.store') }}"] > div > .card { position: static !important; }
    }
</style>
@endpush

@section('content')
<form action="{{ route('faktur.store') }}" method="POST">
    @csrf
    @unless($restockPlan)
        <div class="alert" style="margin-bottom:16px;background:rgba(245,166,35,.08);border:1px solid rgba(245,166,35,.2);color:#d8b66d">
            Faktur disimpan sebagai draft. Stok bertambah setelah pembelian dikonfirmasi.
        </div>
    @endunless
    @if($restockPlan)
        <input type="hidden" name="restock_plan_id" value="{{ $restockPlan->id }}">
    @endif

    @if($restockPlan)
    <div class="alert" style="margin-bottom:16px;background:rgba(245,166,35,.08);border:1px solid rgba(245,166,35,.2);color:#d8b66d">
        Acuan dari draft RP-{{ str_pad((string) $restockPlan->id, 5, '0', STR_PAD_LEFT) }}.
        Produk dan jumlah sudah diisi. Masukkan harga beli sesuai faktur aktual; draft tidak mengubah stok.
    </div>
    @endif

    <div style="display:grid;grid-template-columns:minmax(0,1fr) 300px;gap:20px;align-items:start">
        <div>
            <div class="card mb-4">
                <div class="card-header">
                    <span class="card-title">Informasi Faktur</span>
                </div>
                <div class="card-body">
                    <div class="form-row">
                        <div class="form-group">
                            <label>No. Faktur *</label>
                            <input type="text" name="no_faktur"
                                value="{{ old('no_faktur') }}" required>
                        </div>
                        <div class="form-group">
                            <label>Tanggal Faktur *</label>
                            <input type="date" name="tanggal_faktur"
                                value="{{ old('tanggal_faktur', date('Y-m-d')) }}"
                                max="{{ date('Y-m-d') }}" required>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Supplier</label>
                            <input type="text" name="nama_supplier"
                                list="supplier-list" autocomplete="off"
                                value="{{ old('nama_supplier', $supplierPrefill ?? '') }}"
                                placeholder="Pilih atau ketik supplier baru"
                                oninput="toggleSupplierBaru(this.value)">

                            <datalist id="supplier-list">
                                @foreach($suppliers as $s)
                                    <option value="{{ $s->nama_supplier }}"></option>
                                @endforeach
                            </datalist>
                        </div>
                    </div>

                    <div class="form-row" id="supplier-baru-fields" style="display:none">
                        <div class="form-group">
                            <label>Alamat Supplier</label>
                            <input type="text" name="alamat_supplier"
                                value="{{ old('alamat_supplier') }}"
                                placeholder="Alamat supplier">
                        </div>
                        <div class="form-group">
                            <label>No. Telp Supplier</label>
                            <input type="text" name="no_telp_supplier"
                                value="{{ old('no_telp_supplier') }}"
                                placeholder="08xxxxxxxxxx">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Pegawai</label>
                            <select name="id_pegawai">
                                <option value="">— Pilih Pegawai —</option>
                                @foreach($pegawais as $p)
                                    <option value="{{ $p->id_pegawai }}"
                                        {{ old('id_pegawai') == $p->id_pegawai ? 'selected' : '' }}>
                                        {{ $p->nama_pegawai }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <span class="card-title">Detail Barang</span>
                    <button type="button" class="btn btn-secondary btn-sm"
                        onclick="addItem()">+ Tambah Baris</button>
                </div>

                <div class="card-body">
                    @if($errors->any())
                        <div class="alert alert-danger" style="margin-bottom:15px">
                            @foreach($errors->all() as $error)
                                <div>{{ $error }}</div>
                            @endforeach
                        </div>
                    @endif

                    <div style="overflow-x:auto">
                        <div style="min-width:850px">
                            <div style="display:grid;grid-template-columns:2fr 1fr 1fr 1fr 80px 120px 36px;gap:8px;margin-bottom:8px">
                                <span class="text-muted">Nama Barang</span>
                                <span class="text-muted">Satuan</span>
                                <span class="text-muted">Harga Beli</span>
                                <span class="text-muted">Harga Jual</span>
                                <span class="text-muted">Qty</span>
                                <span class="text-muted">Subtotal</span>
                                <span></span>
                            </div>

                            <div id="items-container">
                                <div class="item-row"
                                    style="display:grid;grid-template-columns:2fr 1fr 1fr 1fr 80px 120px 36px;gap:8px;margin-bottom:8px">

                                    @if($restockPlan)
                                        <input type="hidden" name="items[0][restock_plan_item_id]"
                                            class="restock-plan-item-input" value="">
                                    @endif
                                    <select name="items[0][id_barang]"
                                        class="barang-select" onchange="pilihBarang(this)" required>
                                        <option value="">— Pilih Barang —</option>
                                        @foreach($barangs as $barang)
                                            <option value="{{ $barang->id_barang }}"
                                                data-satuan="{{ $barang->satuan }}"
                                                data-harga="{{ $barang->harga }}">
                                                {{ $barang->nama_barang }} ({{ $barang->id_barang }})
                                            </option>
                                        @endforeach
                                    </select>

                                    <input type="text" name="items[0][satuan]"
                                        class="satuan-input" placeholder="Satuan" readonly required>

                                    <input type="number" name="items[0][harga_satuan]"
                                        class="harga-input" min="0" placeholder="Harga beli"
                                        oninput="updateSubtotal(this)" required>

                                    <input type="number" name="items[0][harga_jual]"
                                        class="harga-jual-input" min="0" placeholder="Harga jual"
                                        readonly>

                                    <input type="number" name="items[0][quantity]"
                                        class="qty-input" min="1" value="1"
                                        oninput="updateSubtotal(this)" required>

                                    <input type="number" name="items[0][subtotal_faktur]"
                                        class="subtotal-input" value="0" readonly>

                                    <button type="button" onclick="removeItem(this)"
                                        style="background:rgba(239,68,68,.15);color:var(--red);border:1px solid rgba(239,68,68,.3);border-radius:6px;cursor:pointer">×</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <small class="text-muted">
                        Pilih barang dari daftar. Harga beli diisi sesuai faktur supplier.
                        Harga jual mengikuti data master barang.
                    </small>
                </div>
            </div>
        </div>

        <div class="card" style="position:sticky;top:76px">
            <div class="card-header">
                <span class="card-title">Ringkasan</span>
            </div>
            <div class="card-body">
                <div style="display:flex;justify-content:space-between;margin-bottom:15px;padding-bottom:15px;border-bottom:1px solid var(--border)">
                    <span class="text-muted">Total Pembelian</span>
                    <strong id="grand-total" style="font-size:21px;color:var(--accent)">Rp 0</strong>
                </div>

                <button type="submit" class="btn btn-primary"
                    style="width:100%;justify-content:center">
                    Simpan Draft Faktur
                </button>

                <a href="{{ route('faktur.index') }}" class="btn btn-secondary"
                    style="width:100%;justify-content:center;margin-top:8px">
                    Batal
                </a>
            </div>
        </div>
    </div>
</form>

<script>
let rowCount = 1;

const namaSupplierTersedia = {{ Illuminate\Support\Js::from($suppliers->pluck('nama_supplier')) }};
const isRestockPurchase = {{ Illuminate\Support\Js::from($restockPlan !== null) }};
const daftarBarang = {{ Illuminate\Support\Js::from(
    $barangs->map(fn ($barang) => [
        'id' => $barang->id_barang,
        'nama' => $barang->nama_barang,
        'satuan' => $barang->satuan,
        'harga' => $barang->harga,
    ])->values()
) }};
const prefilledPlanItems = @json($restockPlanItems);

function toggleSupplierBaru(value) {
    const sudahAda = namaSupplierTersedia.some(
        n => n.toLowerCase() === value.trim().toLowerCase()
    );

    document.getElementById('supplier-baru-fields').style.display =
        (value.trim() && !sudahAda) ? 'grid' : 'none';
}

function pilihBarang(select) {
    const row = select.closest('.item-row');
    const barang = daftarBarang.find(b => b.id === select.value);

    row.querySelector('.satuan-input').value = barang?.satuan || '';
    row.querySelector('.harga-jual-input').value = barang?.harga || '';

    updateGrandTotal();
}

function buatPilihanBarang() {
    return `
        <option value="">— Pilih Barang —</option>
        ${daftarBarang.map(b => `
            <option value="${b.id}">${b.nama} (${b.id})</option>
        `).join('')}
    `;
}

function addItem() {
    const i = rowCount++;
    const row = document.createElement('div');

    row.className = 'item-row';
    row.style = 'display:grid;grid-template-columns:2fr 1fr 1fr 1fr 80px 120px 36px;gap:8px;margin-bottom:8px;min-width:850px';

    row.innerHTML = `
        ${isRestockPurchase ? `<input type="hidden" name="items[${i}][restock_plan_item_id]" class="restock-plan-item-input" value="">` : ''}
        <select name="items[${i}][id_barang]"
            class="barang-select" onchange="pilihBarang(this)" required>
            ${buatPilihanBarang()}
        </select>

        <input type="text" name="items[${i}][satuan]"
            class="satuan-input" placeholder="Satuan" readonly required>

        <input type="number" name="items[${i}][harga_satuan]"
            class="harga-input" min="0" placeholder="Harga beli"
            oninput="updateSubtotal(this)" required>

        <input type="number" name="items[${i}][harga_jual]"
            class="harga-jual-input" min="0" placeholder="Harga jual"
            readonly>

        <input type="number" name="items[${i}][quantity]"
            class="qty-input" min="1" value="1"
            oninput="updateSubtotal(this)" required>

        <input type="number" name="items[${i}][subtotal_faktur]"
            class="subtotal-input" value="0" readonly>

        <button type="button" onclick="removeItem(this)"
            style="background:rgba(239,68,68,.15);color:var(--red);border:1px solid rgba(239,68,68,.3);border-radius:6px;cursor:pointer">×</button>
    `;

    document.getElementById('items-container').appendChild(row);
}

function removeItem(btn) {
    const rows = document.querySelectorAll('#items-container .item-row');

    if (rows.length <= 1) return;

    btn.closest('.item-row').remove();
    updateGrandTotal();
}

function updateSubtotal(input) {
    const row = input.closest('.item-row');
    const harga = parseFloat(row.querySelector('.harga-input').value) || 0;
    const qty = parseFloat(row.querySelector('.qty-input').value) || 0;

    row.querySelector('.subtotal-input').value = (harga * qty).toFixed(2);

    updateGrandTotal();
}

function updateGrandTotal() {
    let total = 0;

    document.querySelectorAll('.subtotal-input').forEach(el => {
        total += parseFloat(el.value) || 0;
    });

    document.getElementById('grand-total').textContent =
        'Rp ' + total.toLocaleString('id-ID', {maximumFractionDigits: 0});
}

toggleSupplierBaru(document.querySelector('[name="nama_supplier"]').value);

prefilledPlanItems.forEach((item, index) => {
    if (index > 0) addItem();

    const row = document.querySelectorAll('#items-container .item-row')[index];
    const select = row.querySelector('.barang-select');
    select.value = item.id_barang;
    row.querySelector('.restock-plan-item-input').value = item.id;
    pilihBarang(select);
    row.querySelector('.qty-input').value = item.quantity;
    updateSubtotal(row.querySelector('.qty-input'));
});
</script>
@endsection
