<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    protected $table = 'supplier';

    protected $fillable = ['kode', 'nama', 'kontak', 'telepon', 'email', 'alamat', 'aktif'];

    protected $casts = ['aktif' => 'boolean'];
}
