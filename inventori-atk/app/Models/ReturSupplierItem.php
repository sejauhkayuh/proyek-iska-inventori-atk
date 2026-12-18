<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReturSupplierItem extends Model
{
    protected $table = 'retur_supplier_item';

    public $timestamps = false;

    protected $fillable = ['retur_supplier_id', 'barang_id', 'jumlah'];

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'barang_id');
    }
}
