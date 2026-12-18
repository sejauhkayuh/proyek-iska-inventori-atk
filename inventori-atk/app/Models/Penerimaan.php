<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Penerimaan extends Model
{
    protected $table = 'penerimaan';

    public $timestamps = false;

    protected $fillable = ['nomor', 'pesanan_pembelian_id', 'no_surat_jalan', 'catatan', 'diterima_oleh'];

    protected $casts = ['created_at' => 'datetime'];

    public function getRouteKeyName(): string
    {
        return 'nomor';
    }

    public function pesanan(): BelongsTo
    {
        return $this->belongsTo(PesananPembelian::class, 'pesanan_pembelian_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PenerimaanItem::class, 'penerimaan_id');
    }
}
