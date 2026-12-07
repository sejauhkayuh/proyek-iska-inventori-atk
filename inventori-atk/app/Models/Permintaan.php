<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Permintaan extends Model
{
    protected $table = 'permintaan';

    protected $fillable = [
        'nomor', 'kode_barang', 'jumlah', 'pemohon', 'bagian', 'status', 'disetujui_oleh',
        'pemohon_username', 'pemohon_sub',
        'departemen_id', 'catatan', 'disetujui_pada', 'ditolak_oleh', 'alasan_penolakan',
        'diserahkan_oleh', 'diserahkan_pada',
    ];

    protected $casts = ['disetujui_pada' => 'datetime', 'diserahkan_pada' => 'datetime'];

    public function getRouteKeyName(): string
    {
        return 'nomor';
    }

    public function items(): HasMany
    {
        return $this->hasMany(PermintaanItem::class, 'permintaan_id');
    }

    public function departemen(): BelongsTo
    {
        return $this->belongsTo(Departemen::class, 'departemen_id');
    }
}
