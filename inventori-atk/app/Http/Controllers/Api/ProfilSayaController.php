<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * GET /api/v1/saya: "siapa saya menurut token ini?" Dipakai UI setelah login untuk
 * menampilkan nama dan menentukan menu menurut scope.
 */
class ProfilSayaController extends Controller
{
    public function __invoke(Request $request)
    {
        $pengguna = $request->attributes->get('pengguna');

        return response()->json(['data' => [
            'jenis' => $pengguna ? 'pengguna' : 'service-account',
            'username' => $pengguna['username'] ?? null,
            'nama' => $pengguna['nama'] ?? null,
            'peran' => $pengguna['peran'] ?? [],
            'scope' => $request->attributes->get('scope'),
            'klien' => $request->attributes->get('klien'),
        ]]);
    }
}
