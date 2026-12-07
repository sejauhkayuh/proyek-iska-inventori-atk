<?php

namespace App\Services;

use App\Exceptions\BarangTidakDitemukan;
use App\Exceptions\PermintaanBelumDisetujui;
use App\Exceptions\PermintaanSudahDiproses;
use App\Exceptions\StokTidakCukup;
use App\Exceptions\TidakBerhak;
use App\Models\Barang;
use App\Models\Departemen;
use App\Models\Outbox;
use App\Models\Permintaan;
use App\Models\PermintaanItem;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Siklus hidup permintaan ATK:
 *   diajukan -> disetujui -> diserahkan       (jalur normal; stok berkurang saat diserahkan)
 *   diajukan -> ditolak                       (oleh pejabat penyetuju, dengan alasan)
 *   diajukan -> dibatalkan                    (oleh pemohon sendiri)
 * Setiap perubahan status dicatat di audit log dan menerbitkan event lewat outbox, dalam satu transaksi.
 */
class PermintaanService
{
    public function __construct(private readonly StokService $stok)
    {
    }

    /**
     * @param array<int,array{kode_barang:string,jumlah:int}> $items
     */
    public function ajukan(array $items, ?int $departemenId, ?string $bagian, ?string $pemohonBody, ?string $catatan, array $pelaku): Permintaan
    {
        $pemohon = $pelaku['nama'] ?? $pelaku['username'] ?? $pemohonBody;
        if ($pemohon === null) {
            throw ValidationException::withMessages([
                'pemohon' => ['Field pemohon wajib diisi bila token tidak memuat identitas pengguna.'],
            ]);
        }

        $departemen = $departemenId ? Departemen::find($departemenId) : null;
        $namaBagian = $departemen?->nama ?? $bagian;
        if ($namaBagian === null || $namaBagian === '') {
            throw ValidationException::withMessages(['bagian' => ['Departemen atau bagian wajib diisi.']]);
        }

        $barang = Barang::whereIn('kode', array_column($items, 'kode_barang'))->get()->keyBy('kode');
        foreach ($items as $i => $item) {
            $b = $barang->get($item['kode_barang']);
            if (! $b) {
                throw new BarangTidakDitemukan($item['kode_barang']);
            }
            if (! $b->aktif) {
                throw ValidationException::withMessages(["items.{$i}.kode_barang" => ["Barang {$b->kode} tidak aktif."]]);
            }
        }

        $permintaan = DB::transaction(function () use ($items, $departemen, $namaBagian, $pemohon, $catatan, $pelaku) {
            $nomor = sprintf('PRM-%04d', ((int) Permintaan::max('id')) + 1);

            $p = Permintaan::create([
                'nomor' => $nomor,
                'kode_barang' => $items[0]['kode_barang'],
                'jumlah' => $items[0]['jumlah'],
                'pemohon' => $pemohon,
                'bagian' => $namaBagian,
                'status' => 'diajukan',
                'pemohon_username' => $pelaku['username'] ?? null,
                'pemohon_sub' => $pelaku['sub'] ?? null,
                'departemen_id' => $departemen?->id,
                'catatan' => $catatan,
            ]);

            foreach ($items as $item) {
                PermintaanItem::create(['permintaan_id' => $p->id, 'kode_barang' => $item['kode_barang'], 'jumlah' => $item['jumlah']]);
            }

            Outbox::catat('PermintaanAtkDiajukan', 'permintaan.diajukan', $this->payload($p, $items));
            Audit::catat($pelaku, 'permintaan.diajukan', 'permintaan', $p->nomor, "{$pemohon} mengajukan ".count($items).' jenis barang', ['items' => $items]);

            return $p;
        });

        if (config('atk.persetujuan_permintaan') === 'otomatis') {
            $permintaan = $this->setujui($permintaan, ['oleh' => 'sistem'], 'Disetujui otomatis sesuai kebijakan perusahaan.');
        }

        return $permintaan;
    }

    public function setujui(Permintaan $permintaan, array $pelaku, ?string $catatan = null): Permintaan
    {
        return DB::transaction(function () use ($permintaan, $pelaku, $catatan) {
            $p = $this->kunci($permintaan);
            if ($p->status !== 'diajukan') {
                throw new PermintaanSudahDiproses($p->nomor, $p->status);
            }

            $oleh = $pelaku['oleh'] ?? 'tidak-diketahui';
            $p->update(['status' => 'disetujui', 'disetujui_oleh' => $oleh, 'disetujui_pada' => now()]);

            Outbox::catat('PermintaanAtkDisetujui', 'permintaan.disetujui', $this->payload($p, $this->itemsDari($p), ['disetujui_oleh' => $oleh]));
            Audit::catat($pelaku, 'permintaan.disetujui', 'permintaan', $p->nomor, $catatan);

            return $p;
        });
    }

    public function tolak(Permintaan $permintaan, array $pelaku, string $alasan): Permintaan
    {
        return DB::transaction(function () use ($permintaan, $pelaku, $alasan) {
            $p = $this->kunci($permintaan);
            if ($p->status !== 'diajukan') {
                throw new PermintaanSudahDiproses($p->nomor, $p->status);
            }

            $oleh = $pelaku['oleh'] ?? 'tidak-diketahui';
            $p->update(['status' => 'ditolak', 'ditolak_oleh' => $oleh, 'alasan_penolakan' => $alasan]);

            Outbox::catat('PermintaanAtkDitolak', 'permintaan.ditolak', $this->payload($p, $this->itemsDari($p), ['ditolak_oleh' => $oleh, 'alasan' => $alasan]));
            Audit::catat($pelaku, 'permintaan.ditolak', 'permintaan', $p->nomor, $alasan);

            return $p;
        });
    }

    public function batalkan(Permintaan $permintaan, array $pelaku): Permintaan
    {
        return DB::transaction(function () use ($permintaan, $pelaku) {
            $p = $this->kunci($permintaan);

            if ($pelaku['username'] === null || $p->pemohon_username !== $pelaku['username']) {
                throw new TidakBerhak('Hanya pemohon yang dapat membatalkan permintaannya.');
            }
            if ($p->status !== 'diajukan') {
                throw new PermintaanSudahDiproses($p->nomor, $p->status);
            }

            $p->update(['status' => 'dibatalkan']);
            Audit::catat($pelaku, 'permintaan.dibatalkan', 'permintaan', $p->nomor, 'Dibatalkan oleh pemohon');

            return $p;
        });
    }

    /**
     * Gudang menyerahkan barang: semua item harus tersedia (semua atau tidak sama sekali).
     * Stok berkurang, riwayat stok dicatat atas nama petugas, dan event diterbitkan, dalam satu transaksi.
     */
    public function serahkan(Permintaan $permintaan, array $pelaku): Permintaan
    {
        return DB::transaction(function () use ($permintaan, $pelaku) {
            $p = $this->kunci($permintaan);

            if ($p->status === 'diajukan') {
                throw new PermintaanBelumDisetujui($p->nomor);
            }
            if ($p->status !== 'disetujui') {
                throw new PermintaanSudahDiproses($p->nomor, $p->status);
            }

            $items = $this->itemsDari($p);
            usort($items, fn ($a, $b) => strcmp($a['kode_barang'], $b['kode_barang']));

            $barang = Barang::whereIn('kode', array_column($items, 'kode_barang'))->lockForUpdate()->get()->keyBy('kode');
            $kurang = [];
            foreach ($items as $item) {
                $tersedia = (int) ($barang->get($item['kode_barang'])?->stok ?? 0);
                if ($tersedia < $item['jumlah']) {
                    $kurang[] = ['kode' => $item['kode_barang'], 'tersedia' => $tersedia, 'diminta' => $item['jumlah']];
                }
            }
            if ($kurang !== []) {
                $uraian = implode('; ', array_map(fn ($k) => "{$k['kode']} (tersedia {$k['tersedia']}, diminta {$k['diminta']})", $kurang));
                throw new StokTidakCukup($kurang[0]['kode'], $kurang[0]['tersedia'], $kurang[0]['diminta'], "Stok tidak cukup untuk: {$uraian}.");
            }

            foreach ($items as $item) {
                $this->stok->terapkan($item['kode_barang'], -$item['jumlah'], 'barang_keluar', $pelaku, $p->nomor);
            }

            $oleh = $pelaku['oleh'] ?? 'tidak-diketahui';
            $p->update(['status' => 'diserahkan', 'diserahkan_oleh' => $oleh, 'diserahkan_pada' => now()]);

            Outbox::catat('PermintaanAtkDiserahkan', 'permintaan.diserahkan', $this->payload($p, $items, ['diserahkan_oleh' => $oleh]));
            Audit::catat($pelaku, 'permintaan.diserahkan', 'permintaan', $p->nomor, count($items).' jenis barang diserahkan', ['items' => $items]);

            return $p;
        });
    }

    private function kunci(Permintaan $permintaan): Permintaan
    {
        return Permintaan::where('id', $permintaan->id)->lockForUpdate()->firstOrFail();
    }

    /** @return array<int,array{kode_barang:string,jumlah:int}> */
    private function itemsDari(Permintaan $p): array
    {
        return $p->items()->orderBy('id')->get(['kode_barang', 'jumlah'])
            ->map(fn ($i) => ['kode_barang' => $i->kode_barang, 'jumlah' => (int) $i->jumlah])->all();
    }

    /**
     * Isi event. Field kode_barang dan jumlah (barang pertama) dipertahankan agar konsumen lama tetap berfungsi;
     * seluruh barang ada di "items".
     */
    private function payload(Permintaan $p, array $items, array $tambahan = []): array
    {
        return array_merge([
            'nomor' => $p->nomor,
            'kode_barang' => $items[0]['kode_barang'] ?? $p->kode_barang,
            'jumlah' => $items[0]['jumlah'] ?? $p->jumlah,
            'items' => $items,
            'pemohon' => $p->pemohon,
            'bagian' => $p->bagian,
            'terjadi_pada' => now()->toIso8601String(),
        ], $tambahan);
    }
}
