<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RestockPlanItem extends Model
{
    protected $fillable = [
        'restock_plan_id',
        'id_barang',
        'recommended_quantity',
        'purchase_quantity',
        'id_supplier',
        'supplier_name',
        'harga_beli_estimasi',
        'source_faktur_id',
        'tanggal_sumber_harga',
    ];

    protected function casts(): array
    {
        return [
            'harga_beli_estimasi' => 'decimal:2',
            'tanggal_sumber_harga' => 'date',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(RestockPlan::class, 'restock_plan_id');
    }

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'id_barang', 'id_barang');
    }

    public function purchaseDetails(): HasMany
    {
        return $this->hasMany(DetailFaktur::class);
    }
}
