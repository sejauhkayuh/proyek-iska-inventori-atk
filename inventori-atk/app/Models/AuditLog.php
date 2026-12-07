<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Jejak audit: siapa melakukan apa, kapan. Baris hanya ditambah, tidak pernah diubah. */
class AuditLog extends Model
{
    protected $table = 'audit_log';

    public $timestamps = false;

    protected $fillable = ['pelaku', 'sub', 'klien', 'aksi', 'entitas', 'entitas_id', 'keterangan', 'data'];

    protected $casts = ['data' => 'array'];
}
