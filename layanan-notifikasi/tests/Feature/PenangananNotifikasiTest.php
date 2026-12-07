<?php

namespace Tests\Feature;

use App\Models\LogNotifikasi;
use App\Notifikasi\PenangananNotifikasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class PenangananNotifikasiTest extends TestCase
{
    use RefreshDatabase;

    private function diajukan(): array
    {
        return [
            'nomor' => 'PRM-0001',
            'kode_barang' => 'ATK-001',
            'jumlah' => 2,
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 2], ['kode_barang' => 'ATK-002', 'jumlah' => 5]],
            'pemohon' => 'Budi Santoso',
            'bagian' => 'Finance',
        ];
    }

    private function stok(int $sesudah, int $minimum = 5): array
    {
        return [
            'kode' => 'ATK-001',
            'perubahan' => -3,
            'alasan' => 'barang_keluar',
            'stok_sesudah' => $sesudah,
            'stok_minimum' => $minimum,
        ];
    }

    private function handler(): PenangananNotifikasi
    {
        return app(PenangananNotifikasi::class);
    }

    public function test_permintaan_diajukan_dicatat_untuk_kepala_purchasing_dengan_rincian_barang(): void
    {
        $baru = $this->handler()->tangani('11111111-1111-1111-1111-111111111111', 'permintaan.diajukan', $this->diajukan());

        $this->assertTrue($baru);
        $log = LogNotifikasi::first();
        $this->assertSame('permintaan-baru', $log->jenis);
        $this->assertSame('kepala-purchasing', $log->penerima);
        $this->assertStringContainsString('PRM-0001', $log->isi);
        $this->assertStringContainsString('2 x ATK-001, 5 x ATK-002', $log->isi);
    }

    public function test_pesan_lama_tanpa_items_tetap_diterima(): void
    {
        $lama = ['nomor' => 'PRM-0001', 'kode_barang' => 'ATK-001', 'jumlah' => 2, 'pemohon' => 'Budi', 'bagian' => 'Finance'];

        $this->assertTrue($this->handler()->tangani('99999999-9999-9999-9999-999999999999', 'permintaan.diajukan', $lama));
        $this->assertStringContainsString('2 x ATK-001', LogNotifikasi::first()->isi);
    }

    public function test_persetujuan_diberitahukan_ke_petugas_gudang(): void
    {
        $this->handler()->tangani('22222222-2222-2222-2222-222222222222', 'permintaan.disetujui',
            $this->diajukan() + ['disetujui_oleh' => 'kepala']);

        $log = LogNotifikasi::first();
        $this->assertSame('permintaan-disetujui', $log->jenis);
        $this->assertSame('petugas-gudang', $log->penerima);
        $this->assertStringContainsString('kepala', $log->isi);
    }

    public function test_penyerahan_dan_penolakan_diberitahukan_ke_pemohon(): void
    {
        $this->handler()->tangani('33333333-3333-3333-3333-333333333333', 'permintaan.diserahkan',
            ['nomor' => 'PRM-0001', 'pemohon' => 'Budi Santoso', 'diserahkan_oleh' => 'gudang']);
        $this->handler()->tangani('44444444-4444-4444-4444-444444444444', 'permintaan.ditolak',
            ['nomor' => 'PRM-0002', 'pemohon' => 'Sari Wulandari', 'ditolak_oleh' => 'kepala', 'alasan' => 'Anggaran habis']);

        $this->assertSame('Budi Santoso', LogNotifikasi::where('jenis', 'permintaan-diserahkan')->value('penerima'));
        $ditolak = LogNotifikasi::where('jenis', 'permintaan-ditolak')->first();
        $this->assertSame('Sari Wulandari', $ditolak->penerima);
        $this->assertStringContainsString('Anggaran habis', $ditolak->isi);
    }

    public function test_pesan_dengan_message_id_sama_tidak_dicatat_dua_kali(): void
    {
        $id = '55555555-5555-5555-5555-555555555555';

        $this->assertTrue($this->handler()->tangani($id, 'permintaan.diajukan', $this->diajukan()));
        $this->assertFalse($this->handler()->tangani($id, 'permintaan.diajukan', $this->diajukan()));

        $this->assertSame(1, LogNotifikasi::count());
    }

    public function test_pesan_tanpa_field_wajib_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler()->tangani('66666666-6666-6666-6666-666666666666', 'permintaan.diajukan', ['nomor' => 'PRM-0001']);
    }

    public function test_pesan_tanpa_message_id_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler()->tangani(null, 'permintaan.diajukan', $this->diajukan());
    }

    public function test_routing_key_tidak_dikenal_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler()->tangani('77777777-7777-7777-7777-777777777777', 'permintaan.aneh', $this->diajukan());
    }

    public function test_stok_di_bawah_minimum_menjadi_peringatan_menipis(): void
    {
        $this->handler()->tangani('88888888-8888-8888-8888-888888888888', 'stok.barang_keluar', $this->stok(sesudah: 4));

        $this->assertSame('stok-menipis', LogNotifikasi::first()->jenis);
    }

    public function test_stok_aman_hanya_dicatat_sebagai_info(): void
    {
        $this->handler()->tangani('aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'stok.barang_keluar', $this->stok(sesudah: 20));

        $this->assertSame('info-stok', LogNotifikasi::first()->jenis);
    }
}
