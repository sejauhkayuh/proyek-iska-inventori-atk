<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Status: draf -> dipesan -> diterima_sebagian -> selesai; draf/dipesan -> dibatalkan.
 */
class PesananPembelian extends Model
{
    public const DRAF = 'draf';
    public const DIPESAN = 'dipesan';
    public const DITERIMA_SEBAGIAN = 'diterima_sebagian';
    public const SELESAI = 'selesai';
    public const DIBATALKAN = 'dibatalkan';

    protected $table = 'pesanan_pembelian';

    protected $fillable = [
        'nomor', 'supplier_id', 'status', 'catatan',
        'dibuat_oleh', 'dipesan_oleh', 'dipesan_pada', 'dibatalkan_oleh',
    ];

    protected $casts = ['dipesan_pada' => 'datetime'];

    public function getRouteKeyName(): string
    {
        return 'nomor';
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PesananPembelianItem::class, 'pesanan_pembelian_id');
    }

    public function penerimaan(): HasMany
    {
        return $this->hasMany(Penerimaan::class, 'pesanan_pembelian_id');
    }

    public function retur(): HasMany
    {
        return $this->hasMany(ReturSupplier::class, 'pesanan_pembelian_id');
    }
}
