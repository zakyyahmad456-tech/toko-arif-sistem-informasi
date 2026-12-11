<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $stock_opname_id
 * @property string $id_barang
 * @property int $stok_sistem
 * @property int|null $stok_fisik
 * @property int|null $stok_sebelum
 * @property int|null $stok_sesudah
 * @property int|null $selisih
 */
class StockOpnameItem extends Model
{
    protected $fillable = [
        'stock_opname_id',
        'id_barang',
        'stok_sistem',
        'stok_fisik',
        'stok_sebelum',
        'stok_sesudah',
        'selisih',
    ];

    public function stockOpname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class);
    }

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'id_barang', 'id_barang');
    }
}
