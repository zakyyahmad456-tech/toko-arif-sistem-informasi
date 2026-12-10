<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreFakturRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'no_faktur' => 'required|string|max:50',
            'tanggal_faktur' => 'required|date|before_or_equal:today',

            'nama_supplier' => 'nullable|string|max:100',
            'alamat_supplier' => 'nullable|string|max:255',
            'no_telp_supplier' => 'nullable|string|max:20',
            'id_pegawai' => 'nullable|exists:pegawai,id_pegawai',
            'restock_plan_id' => 'nullable|integer|exists:restock_plans,id',

            'items' => 'required|array|min:1',
            'items.*.id_barang' => 'required|exists:barang,id_barang',
            'items.*.restock_plan_item_id' => 'nullable|integer|exists:restock_plan_items,id',
            'items.*.quantity' => 'required|integer|min:1|max:2147483647',
            'items.*.harga_satuan' => 'required|numeric|min:0',
            'items.*.subtotal_faktur' => 'nullable|numeric|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'tanggal_faktur.before_or_equal' => 'Tanggal faktur tidak boleh lebih dari hari ini.',
            'items.required' => 'Minimal harus ada 1 barang dalam faktur.',
            'items.*.id_barang.required' => 'Barang wajib dipilih.',
            'items.*.id_barang.exists' => 'Barang yang dipilih tidak ditemukan.',
            'items.*.quantity.required' => 'Quantity barang wajib diisi.',
            'items.*.quantity.min' => 'Quantity barang minimal 1.',
            'items.*.harga_satuan.required' => 'Harga beli wajib diisi.',
            'items.*.harga_satuan.min' => 'Harga beli tidak boleh negatif.',
        ];
    }
}
