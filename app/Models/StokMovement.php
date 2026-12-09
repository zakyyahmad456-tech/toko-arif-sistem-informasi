<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StokMovement extends Model
{
    protected $table = 'stok_movements';

    protected $fillable = [
        'id_barang',
        'jenis',
        'jumlah',
        'stok_sebelum',
        'stok_sesudah',
        'keterangan',
        'referensi_tipe',
        'referensi_id',
        'dibalik_dari_id',
    ];

    public function barang()
    {
        return $this->belongsTo(Barang::class, 'id_barang', 'id_barang');
    }

    public function dibalikDari()
    {
        return $this->belongsTo(self::class, 'dibalik_dari_id');
    }

    public function pembalikan()
    {
        return $this->hasOne(self::class, 'dibalik_dari_id');
    }
}