<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PenerimaanItem extends Model
{
    protected $table = 'penerimaan_item';

    public $timestamps = false;

    protected $fillable = ['penerimaan_id', 'barang_id', 'jumlah'];

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'barang_id');
    }
}
