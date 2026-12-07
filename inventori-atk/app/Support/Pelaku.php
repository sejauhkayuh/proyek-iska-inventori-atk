<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Identitas pemanggil menurut access token (diisi oleh middleware VerifikasiJwt).
 *
 * - username/nama/sub: ada bila token milik pengguna yang login; null untuk service account.
 * - klien: aplikasi yang meminta token (claim azp).
 * - boleh_*: turunan dari scope. Bila middleware tidak berjalan (mis. test yang melewati autentikasi),
 *   pemanggil dianggap boleh semuanya.
 * - lihat_semua: boleh melihat permintaan semua orang (petugas gudang, pejabat penyetuju, laporan/audit).
 * - oleh: label untuk jejak audit: username, atau "klien:<azp>" untuk service account.
 */
class Pelaku
{
    public static function dari(Request $request): array
    {
        $pengguna = $request->attributes->get('pengguna');
        $scope = $request->attributes->get('scope');
        $klien = $request->attributes->get('klien');
        $username = $pengguna['username'] ?? null;
        $punya = fn (string $s) => $scope === null || in_array($s, $scope, true);

        return [
            'username' => $username,
            'nama' => $pengguna['nama'] ?? null,
            'sub' => $pengguna['sub'] ?? null,
            'klien' => $klien,
            'boleh_kelola' => $punya('atk:kelola'),
            'boleh_setujui' => $punya('atk:setujui'),
            'boleh_master' => $punya('atk:master'),
            'lihat_semua' => $scope === null || array_intersect(['atk:kelola', 'atk:setujui', 'atk:laporan'], $scope) !== [],
            'oleh' => $username ?? ($klien ? "klien:{$klien}" : 'tidak-diketahui'),
        ];
    }
}
