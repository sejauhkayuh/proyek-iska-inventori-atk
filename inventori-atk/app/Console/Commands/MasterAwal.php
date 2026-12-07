<?php

namespace App\Console\Commands;

use App\Models\Departemen;
use App\Models\Kategori;
use App\Models\Lokasi;
use Illuminate\Console\Command;

/** Mengisi contoh data master awal. Hanya mengisi tabel yang masih kosong; aman dijalankan ulang. */
class MasterAwal extends Command
{
    protected $signature = 'atk:master-awal';

    protected $description = 'Mengisi contoh data master awal (kategori, departemen, lokasi) bila tabelnya masih kosong';

    public function handle(): int
    {
        if (Kategori::count() === 0) {
            foreach (['Alat Tulis', 'Kertas', 'Tinta dan Toner', 'Perlengkapan Kantor', 'Lainnya'] as $nama) {
                Kategori::create(['nama' => $nama]);
            }
            $this->info('Kategori awal dibuat.');
        }

        if (Lokasi::count() === 0) {
            Lokasi::create(['kode' => 'GDG-A', 'nama' => 'Gudang ATK - Rak A']);
            Lokasi::create(['kode' => 'GDG-B', 'nama' => 'Gudang ATK - Rak B']);
            $this->info('Lokasi awal dibuat.');
        }

        if (Departemen::count() === 0) {
            foreach ([['FIN', 'Finance'], ['HRD', 'HRD'], ['PRD', 'Produksi'], ['PUR', 'Purchasing'], ['GDG', 'Gudang']] as [$kode, $nama]) {
                Departemen::create(['kode' => $kode, 'nama' => $nama]);
            }
            $this->info('Departemen contoh dibuat. Sesuaikan dengan struktur perusahaan di menu Master Data.');
        }

        return self::SUCCESS;
    }
}
