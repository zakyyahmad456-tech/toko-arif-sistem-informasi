<?php

namespace App\Services;

use App\Models\DetailNota;
use Illuminate\Database\Eloquent\Collection;

class InventorySalesHistory
{
    public function productTotals(array $dateRange): Collection
    {
        return DetailNota::query()
            ->whereNotNull('id_barang')
            ->whereHas('nota', fn ($query) => $query->whereBetween('tanggal_nota', $dateRange))
            ->select('id_barang')
            ->selectRaw('SUM(banyaknya) as total_terjual')
            ->selectRaw('SUM(subtotal_nota) as nilai_penjualan')
            ->groupBy('id_barang')
            ->get()
            ->keyBy('id_barang');
    }
}
