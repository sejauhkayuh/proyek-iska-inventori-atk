<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Barang extends Model
{
    protected $table = 'barang';

    protected $fillable = [
        'kode', 'nama', 'satuan', 'stok', 'stok_minimum',
        'kategori_id', 'lokasi_id', 'aktif', 'deskripsi',
    ];

    protected $casts = ['aktif' => 'boolean'];

    public function getRouteKeyName(): string
    {
        return 'kode';
    }

    public function kategori(): BelongsTo
    {
        return $this->belongsTo(Kategori::class, 'kategori_id');
    }

    public function lokasi(): BelongsTo
    {
        return $this->belongsTo(Lokasi::class, 'lokasi_id');
    }
}
