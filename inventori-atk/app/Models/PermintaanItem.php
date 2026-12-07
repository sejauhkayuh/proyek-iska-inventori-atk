<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PermintaanItem extends Model
{
    protected $table = 'permintaan_item';

    public $timestamps = false;

    protected $fillable = ['permintaan_id', 'kode_barang', 'jumlah'];

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'kode_barang', 'kode');
    }
}
