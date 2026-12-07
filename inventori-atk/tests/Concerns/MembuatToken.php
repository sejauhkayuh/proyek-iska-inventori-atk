<?php

namespace Tests\Concerns;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;

/**
 * Membuat access token palsu yang ditandatangani kunci khusus test, dan memalsukan alamat JWKS
 * dengan Http::fake(). Test tidak membutuhkan Keycloak, cepat, dan dapat membuat token rusak
 * dengan sengaja.
 *
 * Scope tiap peran meniru pemetaan role -> scope di Keycloak (keycloak/realm-atk.json dan docs/peran-dan-akses.md):
 *   karyawan          atk:baca atk:ajukan
 *   petugas_gudang    atk:baca atk:kelola atk:master atk:laporan
 *   kepala_purchasing atk:baca atk:setujui atk:supplier atk:laporan atk:audit
 *   admin_purchasing  atk:baca atk:master atk:supplier atk:laporan
 *   auditor           atk:baca atk:laporan atk:audit
 *   super_admin       atk:baca atk:master atk:supplier atk:laporan atk:audit
 */
trait MembuatToken
{
    private static $kunciUji;

    private static $kunciLain;

    protected function siapkanKunci(): void
    {
        self::$kunciUji ??= openssl_pkey_get_private(file_get_contents(base_path('tests/Fixtures/kuncikeycloak-uji.pem')));
        self::$kunciLain ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        $rsa = openssl_pkey_get_details(self::$kunciUji)['rsa'];
        $b64 = fn ($x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');

        Http::fake([config('oidc.jwks_url') => Http::response(['keys' => [[
            'kty' => 'RSA', 'kid' => 'kunci-uji', 'use' => 'sig', 'alg' => 'RS256',
            'n' => $b64($rsa['n']), 'e' => $b64($rsa['e']),
        ]]])]);
    }

    /** Token pengguna yang login lewat klien atk-web; $timpa mengganti claim tertentu. */
    protected function token(array $timpa = [], $kunci = null): string
    {
        $dasar = [
            'iss' => config('oidc.issuer'),
            'aud' => config('oidc.audience'),
            'azp' => 'atk-web',
            'sub' => 'id-budi',
            'preferred_username' => 'budi',
            'name' => 'Budi Santoso',
            'realm_access' => ['roles' => ['default-roles-atk', 'offline_access', 'karyawan']],
            'scope' => 'openid atk:baca atk:ajukan',
            'iat' => time(),
            'exp' => time() + 300,
        ];

        return JWT::encode(array_merge($dasar, $timpa), $kunci ?? self::$kunciUji, 'RS256', 'kunci-uji');
    }

    private function tokenPeran(string $username, string $nama, string $peran, string $scope): string
    {
        return $this->token([
            'sub' => "id-{$username}", 'preferred_username' => $username, 'name' => $nama,
            'realm_access' => ['roles' => ['default-roles-atk', $peran]],
            'scope' => "openid {$scope}",
        ]);
    }

    protected function tokenKaryawan(string $username = 'budi', string $nama = 'Budi Santoso'): string
    {
        return $this->tokenPeran($username, $nama, 'karyawan', 'atk:baca atk:ajukan');
    }

    protected function tokenPetugas(): string
    {
        return $this->tokenPeran('gudang', 'Petugas Gudang', 'petugas_gudang', 'atk:baca atk:kelola atk:master atk:laporan');
    }

    protected function tokenKepala(): string
    {
        return $this->tokenPeran('kepala', 'Kepala Purchasing', 'kepala_purchasing', 'atk:baca atk:setujui atk:supplier atk:laporan atk:audit');
    }

    protected function tokenPurchasing(): string
    {
        return $this->tokenPeran('purchasing', 'Admin Purchasing', 'admin_purchasing', 'atk:baca atk:master atk:supplier atk:laporan');
    }

    protected function tokenAuditor(): string
    {
        return $this->tokenPeran('auditor', 'Auditor Internal', 'auditor', 'atk:baca atk:laporan atk:audit');
    }

    protected function tokenSuperAdmin(): string
    {
        return $this->tokenPeran('superadmin', 'Super Admin', 'super_admin', 'atk:baca atk:master atk:supplier atk:laporan atk:audit');
    }

    /** Pegawai yang dapat login tetapi belum diberi peran: token tanpa scope atk:*. */
    protected function tokenTanpaPeran(): string
    {
        return $this->token([
            'sub' => 'id-tamu', 'preferred_username' => 'tamu', 'name' => 'Tamu Uji',
            'realm_access' => ['roles' => ['default-roles-atk']],
            'scope' => 'openid',
        ]);
    }

    /** Token service account (client credentials): tanpa preferred_username. */
    protected function tokenMesin(): string
    {
        return JWT::encode([
            'iss' => config('oidc.issuer'),
            'aud' => config('oidc.audience'),
            'azp' => 'atk-skrip',
            'sub' => 'id-atk-skrip',
            'scope' => 'atk:baca atk:ajukan atk:kelola atk:setujui',
            'iat' => time(),
            'exp' => time() + 300,
        ], self::$kunciUji, 'RS256', 'kunci-uji');
    }

    protected function tokenDenganKunciLain(): string
    {
        return $this->token([], self::$kunciLain);
    }
}
