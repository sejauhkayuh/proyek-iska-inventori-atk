<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Jejak audit perubahan stok sekaligus buku transaksi: siapa, lewat aplikasi apa, kapan, dan berapa.
 * Baris hanya ditambah, tidak pernah diubah.
 */
class RiwayatStok extends Model
{
    protected $table = 'riwayat_stok';

    public $timestamps = false;

    protected $fillable = [
        'barang_id', 'perubahan', 'alasan', 'stok_sesudah',
        'oleh', 'sub', 'klien', 'permintaan_nomor',
    ];
}
