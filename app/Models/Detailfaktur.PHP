<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DetailFaktur extends Model
{
    use SoftDeletes;

    protected $table = 'detail_faktur';

    protected $fillable = [
        'id_faktur',
        'id_barang',
        'quantity',
        'harga_beli',
        'subtotal_faktur',
        'restock_plan_item_id',
    ];

    public function faktur(): BelongsTo
    {
        return $this->belongsTo(Faktur::class, 'id_faktur', 'id_faktur');
    }

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'id_barang', 'id_barang');
    }

    public function restockPlanItem(): BelongsTo
    {
        return $this->belongsTo(RestockPlanItem::class);
    }
}
