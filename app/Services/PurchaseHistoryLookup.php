<?php

namespace App\Services;

use App\Models\DetailFaktur;

class PurchaseHistoryLookup
{
    public function latestForProducts(array $productIds): array
    {
        if ($productIds === []) {
            return ['supplier' => collect(), 'price' => collect()];
        }

        $baseQuery = DetailFaktur::query()
            ->join('faktur', 'faktur.id_faktur', '=', 'detail_faktur.id_faktur')
            ->whereIn('detail_faktur.id_barang', $productIds)
            ->where('faktur.status', 'confirmed')
            ->whereNull('faktur.deleted_at')
            ->select('detail_faktur.*')
            ->orderByDesc('faktur.tanggal_faktur')
            ->orderByDesc('detail_faktur.id');

        $supplierHistory = (clone $baseQuery)
            ->with('faktur.supplier')
            ->get()
            ->unique('id_barang')
            ->keyBy('id_barang');

        $pricedHistory = (clone $baseQuery)
            ->whereNotNull('detail_faktur.harga_beli')
            ->with('faktur')
            ->get()
            ->unique('id_barang')
            ->keyBy('id_barang');

        return [
            'supplier' => $supplierHistory,
            'price' => $pricedHistory,
        ];
    }
}
