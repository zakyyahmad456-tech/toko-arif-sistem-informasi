<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RestockPlan extends Model
{
    protected $fillable = [
        'created_by',
        'status',
        'periode_analisis',
        'tanggal_mulai',
        'tanggal_selesai',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(RestockPlanItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function fakturs(): HasMany
    {
        return $this->hasMany(Faktur::class);
    }
}
