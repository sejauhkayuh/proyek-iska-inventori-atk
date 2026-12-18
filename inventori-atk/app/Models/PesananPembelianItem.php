<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PesananPembelianItem extends Model
{
    protected $table = 'pesanan_pembelian_item';

    public $timestamps = false;

    protected $fillable = [
        'pesanan_pembelian_id', 'barang_id',
        'jumlah_dipesan', 'jumlah_diterima', 'jumlah_diretur', 'harga_satuan',
    ];

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'barang_id');
    }
}
