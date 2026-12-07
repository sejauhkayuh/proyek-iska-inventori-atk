<?php

namespace Tests\Feature;

use App\Models\Barang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MembuatToken;
use Tests\TestCase;

/**
 * Autentikasi: token ada, sah, belum kedaluwarsa, diterbitkan penerbit yang dipercaya,
 * dan ditujukan untuk layanan ini. Rate limiting per pengguna.
 */
class AutentikasiTest extends TestCase
{
    use MembuatToken;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanKunci();

        Barang::create(['kode' => 'ATK-001', 'nama' => 'Kertas A4 80 gram', 'satuan' => 'rim', 'stok' => 10, 'stok_minimum' => 5]);
    }

    public function test_tanpa_token_ditolak_401_problem_json_dengan_www_authenticate(): void
    {
        $this->getJson('/api/v1/barang')
            ->assertStatus(401)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertHeader('WWW-Authenticate', 'Bearer realm="atk-api"')
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/token-tidak-ada');
    }

    public function test_token_kedaluwarsa_ditolak_401(): void
    {
        $token = $this->token(['iat' => time() - 900, 'exp' => time() - 600]);

        $this->withToken($token)->getJson('/api/v1/barang')
            ->assertStatus(401)
            ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"')
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/token-tidak-valid');
    }

    public function test_token_yang_ditandatangani_kunci_lain_ditolak_401(): void
    {
        $this->withToken($this->tokenDenganKunciLain())->getJson('/api/v1/barang')
            ->assertStatus(401)
            ->assertJsonPath('type', 'https://inventori-atk.test/problem/token-tidak-valid');
    }

    public function test_token_untuk_layanan_lain_ditolak_401(): void
    {
        $this->withToken($this->token(['aud' => 'layanan-lain']))->getJson('/api/v1/barang')
            ->assertStatus(401);
    }

    public function test_token_dari_penerbit_lain_ditolak_401(): void
    {
        $this->withToken($this->token(['iss' => 'http://penyerang.test/realms/atk']))->getJson('/api/v1/barang')
            ->assertStatus(401);
    }

    public function test_kode_barang_yang_tidak_ada_tanpa_token_tetap_401_bukan_404(): void
    {
        $this->getJson('/api/v1/barang/XXX-999')->assertStatus(401);
    }

    public function test_token_sah_diterima(): void
    {
        $this->withToken($this->tokenKaryawan())->getJson('/api/v1/barang')
            ->assertOk()
            ->assertJsonPath('data.0.kode', 'ATK-001');
    }

    public function test_profil_saya_menampilkan_pengguna_dari_token(): void
    {
        $this->withToken($this->tokenKaryawan())->getJson('/api/v1/saya')
            ->assertOk()
            ->assertJsonPath('data.jenis', 'pengguna')
            ->assertJsonPath('data.username', 'budi')
            ->assertJsonPath('data.nama', 'Budi Santoso')
            ->assertJsonPath('data.peran', ['karyawan'])
            ->assertJsonPath('data.klien', 'atk-web');
    }

    public function test_profil_saya_untuk_service_account_tidak_punya_username(): void
    {
        $this->withToken($this->tokenMesin())->getJson('/api/v1/saya')
            ->assertOk()
            ->assertJsonPath('data.jenis', 'service-account')
            ->assertJsonPath('data.username', null)
            ->assertJsonPath('data.klien', 'atk-skrip');
    }

    public function test_profil_saya_tetap_membutuhkan_token(): void
    {
        $this->getJson('/api/v1/saya')->assertStatus(401);
    }

    public function test_rate_limiting_dihitung_per_pengguna_dan_dijawab_429(): void
    {
        config(['oidc.batas_per_menit' => 3]);
        $budi = $this->tokenKaryawan('budi', 'Budi Santoso');

        for ($i = 0; $i < 3; $i++) {
            $this->withToken($budi)->getJson('/api/v1/barang')->assertOk();
        }

        $this->withToken($budi)->getJson('/api/v1/barang')
            ->assertStatus(429)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertHeader('Retry-After');

        // Jatah pengguna lain tidak ikut habis.
        $this->withToken($this->tokenKaryawan('sari', 'Sari Wulandari'))->getJson('/api/v1/barang')->assertOk();
    }
}
