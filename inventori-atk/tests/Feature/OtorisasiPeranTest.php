<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\RiwayatStok;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MembuatToken;
use Tests\TestCase;

/**
 * Matriks hak akses enam peran. Keycloak menerjemahkan peran menjadi scope; API memeriksa scope
 * (403 bila kurang). Pemeriksaan ini dilakukan di backend, bukan hanya dengan menyembunyikan menu.
 */
class OtorisasiPeranTest extends TestCase
{
    use MembuatToken;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siapkanKunci();

        Barang::create(['kode' => 'ATK-001', 'nama' => 'Kertas A4 80 gram', 'satuan' => 'rim', 'stok' => 10, 'stok_minimum' => 5]);
    }

    private function tokenUntuk(string $peran): string
    {
        return match ($peran) {
            'karyawan' => $this->tokenKaryawan(),
            'petugas' => $this->tokenPetugas(),
            'kepala' => $this->tokenKepala(),
            'purchasing' => $this->tokenPurchasing(),
            'auditor' => $this->tokenAuditor(),
            'superadmin' => $this->tokenSuperAdmin(),
        };
    }

    /**
     * [metode, uri, isi, peran yang boleh]. Peran lain harus mendapat 403; peran yang boleh tidak boleh 401/403
     * (hasilnya bisa 200, 404, atau 422 tergantung isi, yang penting lolos otorisasi).
     */
    private function matriks(): array
    {
        return [
            ['GET', '/api/v1/barang', [], ['karyawan', 'petugas', 'kepala', 'purchasing', 'auditor', 'superadmin']],
            ['GET', '/api/v1/permintaan', [], ['karyawan', 'petugas', 'kepala', 'purchasing', 'auditor', 'superadmin']],
            ['GET', '/api/v1/departemen', [], ['karyawan', 'petugas', 'kepala', 'purchasing', 'auditor', 'superadmin']],
            ['POST', '/api/v1/permintaan', [], ['karyawan']],
            ['POST', '/api/v1/permintaan/PRM-0001/pembatalan', [], ['karyawan']],
            ['POST', '/api/v1/permintaan/PRM-0001/persetujuan', [], ['kepala']],
            ['POST', '/api/v1/permintaan/PRM-0001/penolakan', [], ['kepala']],
            ['POST', '/api/v1/permintaan/PRM-0001/penyerahan', [], ['petugas']],
            ['POST', '/api/v1/barang', [], ['petugas']],
            ['PUT', '/api/v1/barang/ATK-001', [], ['petugas']],
            ['POST', '/api/v1/barang/ATK-001/penyesuaian-stok', [], ['petugas']],
            ['POST', '/api/v1/kategori', [], ['petugas', 'purchasing', 'superadmin']],
            ['POST', '/api/v1/lokasi', [], ['petugas', 'purchasing', 'superadmin']],
            ['POST', '/api/v1/departemen', [], ['petugas', 'purchasing', 'superadmin']],
            ['GET', '/api/v1/supplier', [], ['kepala', 'purchasing', 'superadmin']],
            ['POST', '/api/v1/supplier', [], ['kepala', 'purchasing', 'superadmin']],
            ['GET', '/api/v1/dashboard', [], ['petugas', 'kepala', 'purchasing', 'auditor', 'superadmin']],
            ['GET', '/api/v1/riwayat-stok', [], ['petugas', 'kepala', 'purchasing', 'auditor', 'superadmin']],
            ['GET', '/api/v1/laporan/stok', [], ['petugas', 'kepala', 'purchasing', 'auditor', 'superadmin']],
            ['GET', '/api/v1/laporan/mutasi', [], ['petugas', 'kepala', 'purchasing', 'auditor', 'superadmin']],
            ['GET', '/api/v1/audit-log', [], ['kepala', 'auditor', 'superadmin']],
        ];
    }

    public function test_matriks_hak_akses_enam_peran(): void
    {
        $semua = ['karyawan', 'petugas', 'kepala', 'purchasing', 'auditor', 'superadmin'];

        foreach ($this->matriks() as [$metode, $uri, $isi, $boleh]) {
            foreach ($semua as $peran) {
                $respons = $this->withToken($this->tokenUntuk($peran))->json($metode, $uri, $isi);

                if (in_array($peran, $boleh, true)) {
                    $this->assertNotContains($respons->getStatusCode(), [401, 403], "{$peran} seharusnya boleh {$metode} {$uri}");
                } else {
                    $this->assertSame(403, $respons->getStatusCode(), "{$peran} seharusnya ditolak (403) pada {$metode} {$uri}");
                }
            }
        }
    }

    public function test_penolakan_karena_scope_membawa_header_www_authenticate(): void
    {
        $this->withToken($this->tokenKaryawan())->postJson('/api/v1/barang', [])
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="atk:kelola"');
    }

    public function test_super_admin_tidak_boleh_menyetujui_atau_mengubah_stok(): void
    {
        $admin = $this->tokenSuperAdmin();

        $this->withToken($admin)->postJson('/api/v1/permintaan/PRM-0001/persetujuan', [])->assertStatus(403);
        $this->withToken($admin)->postJson('/api/v1/barang/ATK-001/penyesuaian-stok', ['perubahan' => 5, 'alasan' => 'barang_masuk'])->assertStatus(403);

        $this->assertSame(10, Barang::where('kode', 'ATK-001')->value('stok'));
    }

    public function test_pegawai_tanpa_peran_dapat_login_tetapi_tidak_boleh_membaca_data(): void
    {
        $tamu = $this->tokenTanpaPeran();

        $this->withToken($tamu)->getJson('/api/v1/saya')->assertOk()->assertJsonPath('data.peran', []);
        $this->withToken($tamu)->getJson('/api/v1/barang')->assertStatus(403);
        $this->withToken($tamu)->getJson('/api/v1/permintaan')->assertStatus(403);
        $this->withToken($tamu)->getJson('/api/v1/dashboard')->assertStatus(403);
    }

    public function test_peran_baru_dikenali_pada_profil_saya(): void
    {
        $this->withToken($this->tokenKepala())->getJson('/api/v1/saya')
            ->assertOk()
            ->assertJsonPath('data.username', 'kepala')
            ->assertJsonPath('data.peran', ['kepala_purchasing']);
    }

    public function test_service_account_tercatat_atas_nama_kliennya(): void
    {
        $this->withToken($this->tokenMesin())->postJson('/api/v1/barang/ATK-001/penyesuaian-stok', ['perubahan' => 5, 'alasan' => 'barang_masuk'])
            ->assertOk();

        $this->assertDatabaseHas('riwayat_stok', ['oleh' => 'klien:atk-skrip', 'sub' => null, 'klien' => 'atk-skrip']);
        $this->assertSame(1, RiwayatStok::count());
    }

    public function test_service_account_wajib_mengisi_pemohon_di_body(): void
    {
        $this->withToken($this->tokenMesin())->postJson('/api/v1/permintaan', ['bagian' => 'Finance', 'kode_barang' => 'ATK-001', 'jumlah' => 1])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['pemohon']]);

        $this->withToken($this->tokenMesin())->postJson('/api/v1/permintaan', ['pemohon' => 'Skrip Demo', 'bagian' => 'Finance', 'kode_barang' => 'ATK-001', 'jumlah' => 1])
            ->assertCreated()
            ->assertJsonPath('data.pemohon', 'Skrip Demo');
    }
}
