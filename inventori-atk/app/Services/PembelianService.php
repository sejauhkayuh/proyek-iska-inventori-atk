<?php

namespace App\Services;

use App\Exceptions\BarangTidakDitemukan;
use App\Exceptions\PembelianKonflik;
use App\Models\Barang;
use App\Models\Outbox;
use App\Models\Penerimaan;
use App\Models\PenerimaanItem;
use App\Models\PesananPembelian;
use App\Models\PesananPembelianItem;
use App\Models\ReturSupplier;
use App\Models\ReturSupplierItem;
use App\Models\Supplier;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Siklus hidup pembelian ATK:
 *   draf -> dipesan -> diterima_sebagian -> selesai   (penerimaan menambah stok)
 *   draf | dipesan -> dibatalkan                      (selama belum ada barang yang diterima)
 *   diterima_sebagian | selesai -> retur ke supplier  (retur mengurangi stok)
 * Setiap perubahan dicatat di audit log dan outbox dalam satu transaksi dengan perubahan stok.
 * Stok hanya diubah lewat StokService.
 */
class PembelianService
{
    public function __construct(private readonly StokService $stok)
    {
    }

    /**
     * @param array<int,array{kode_barang:string,jumlah:int,harga_satuan?:int|null}> $items
     */
    public function buat(int $supplierId, array $items, ?string $catatan, array $pelaku): PesananPembelian
    {
        $supplier = Supplier::findOrFail($supplierId);
        if (! $supplier->aktif) {
            throw ValidationException::withMessages(['supplier_id' => ["Supplier {$supplier->kode} tidak aktif."]]);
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

        return DB::transaction(function () use ($supplier, $items, $catatan, $pelaku, $barang) {
            $nomor = sprintf('PO-%04d', ((int) PesananPembelian::max('id')) + 1);

            $p = PesananPembelian::create([
                'nomor' => $nomor,
                'supplier_id' => $supplier->id,
                'status' => PesananPembelian::DRAF,
                'catatan' => $catatan,
                'dibuat_oleh' => $pelaku['oleh'] ?? 'tidak-diketahui',
            ]);

            foreach ($items as $item) {
                PesananPembelianItem::create([
                    'pesanan_pembelian_id' => $p->id,
                    'barang_id' => $barang->get($item['kode_barang'])->id,
                    'jumlah_dipesan' => $item['jumlah'],
                    'harga_satuan' => $item['harga_satuan'] ?? 0,
                ]);
            }

            Audit::catat($pelaku, 'pembelian.dibuat', 'pembelian', $p->nomor, "Pesanan ke {$supplier->nama}", ['items' => $items]);

            return $p;
        });
    }

    public function pesan(PesananPembelian $pesanan, array $pelaku): PesananPembelian
    {
        return DB::transaction(function () use ($pesanan, $pelaku) {
            $p = $this->kunci($pesanan);
            if ($p->status !== PesananPembelian::DRAF) {
                throw new PembelianKonflik("Pesanan {$p->nomor} berstatus {$p->status}; hanya pesanan draf yang dapat dipesan.");
            }

            $oleh = $pelaku['oleh'] ?? 'tidak-diketahui';
            $p->update(['status' => PesananPembelian::DIPESAN, 'dipesan_oleh' => $oleh, 'dipesan_pada' => now()]);

            Outbox::catat('PembelianDipesan', 'pembelian.dipesan', $this->payload($p, ['dipesan_oleh' => $oleh]));
            Audit::catat($pelaku, 'pembelian.dipesan', 'pembelian', $p->nomor, 'Pesanan dikirim ke supplier');

            return $p;
        });
    }

    public function batalkan(PesananPembelian $pesanan, array $pelaku): PesananPembelian
    {
        return DB::transaction(function () use ($pesanan, $pelaku) {
            $p = $this->kunci($pesanan);
            if (! in_array($p->status, [PesananPembelian::DRAF, PesananPembelian::DIPESAN], true)) {
                throw new PembelianKonflik("Pesanan {$p->nomor} berstatus {$p->status}; hanya pesanan draf atau dipesan yang dapat dibatalkan.");
            }

            $sudahDipesan = $p->status === PesananPembelian::DIPESAN;
            $oleh = $pelaku['oleh'] ?? 'tidak-diketahui';
            $p->update(['status' => PesananPembelian::DIBATALKAN, 'dibatalkan_oleh' => $oleh]);

            if ($sudahDipesan) {
                Outbox::catat('PembelianDibatalkan', 'pembelian.dibatalkan', $this->payload($p, ['dibatalkan_oleh' => $oleh]));
            }
            Audit::catat($pelaku, 'pembelian.dibatalkan', 'pembelian', $p->nomor, 'Pesanan dibatalkan');

            return $p;
        });
    }

    /**
     * Barang datang dari supplier. Jumlah per barang tidak boleh melebihi sisa pesanan.
     * Stok bertambah (alasan barang_masuk) dan status pesanan menjadi diterima_sebagian atau selesai.
     *
     * @param array<int,array{kode_barang:string,jumlah:int}> $items
     */
    public function terima(PesananPembelian $pesanan, array $items, ?string $suratJalan, ?string $catatan, array $pelaku): Penerimaan
    {
        return DB::transaction(function () use ($pesanan, $items, $suratJalan, $catatan, $pelaku) {
            $p = $this->kunci($pesanan);
            if (! in_array($p->status, [PesananPembelian::DIPESAN, PesananPembelian::DITERIMA_SEBAGIAN], true)) {
                throw new PembelianKonflik("Pesanan {$p->nomor} berstatus {$p->status}; penerimaan hanya untuk pesanan dipesan atau diterima_sebagian.");
            }

            $baris = $this->barisPesanan($p);
            foreach ($items as $i => $item) {
                $b = $baris->get($item['kode_barang']);
                if (! $b) {
                    throw ValidationException::withMessages(["items.{$i}.kode_barang" => ["Barang {$item['kode_barang']} tidak ada di pesanan {$p->nomor}."]]);
                }
                $sisa = (int) $b->jumlah_dipesan - (int) $b->jumlah_diterima;
                if ($item['jumlah'] > $sisa) {
                    throw ValidationException::withMessages(["items.{$i}.jumlah" => ["Jumlah melebihi sisa pesanan untuk {$item['kode_barang']} (sisa {$sisa})."]]);
                }
            }

            $oleh = $pelaku['oleh'] ?? 'tidak-diketahui';
            $t = Penerimaan::create([
                'nomor' => sprintf('TRM-%04d', ((int) Penerimaan::max('id')) + 1),
                'pesanan_pembelian_id' => $p->id,
                'no_surat_jalan' => $suratJalan,
                'catatan' => $catatan,
                'diterima_oleh' => $oleh,
            ]);

            foreach ($this->urutkan($items) as $item) {
                $b = $baris->get($item['kode_barang']);
                PenerimaanItem::create(['penerimaan_id' => $t->id, 'barang_id' => $b->barang_id, 'jumlah' => $item['jumlah']]);
                $b->increment('jumlah_diterima', $item['jumlah']);
                $this->stok->terapkan($item['kode_barang'], $item['jumlah'], 'barang_masuk', $pelaku);
            }

            $lengkap = $baris->every(fn ($b) => (int) $b->jumlah_diterima >= (int) $b->jumlah_dipesan);
            $p->update(['status' => $lengkap ? PesananPembelian::SELESAI : PesananPembelian::DITERIMA_SEBAGIAN]);

            Outbox::catat('BarangDiterima', 'pembelian.diterima', $this->payload($p, [
                'penerimaan' => $t->nomor,
                'no_surat_jalan' => $suratJalan,
                'diterima' => $items,
                'diterima_oleh' => $oleh,
            ]));
            Audit::catat($pelaku, 'penerimaan.dibuat', 'penerimaan', $t->nomor, "Penerimaan atas {$p->nomor}", ['pesanan' => $p->nomor, 'items' => $items]);

            return $t->refresh();
        });
    }

    /**
     * Barang yang sudah diterima dikembalikan ke supplier (rusak, salah kirim, dan sebagainya).
     * Jumlah retur tidak boleh melebihi jumlah diterima dikurangi yang sudah diretur, dan stok harus mencukupi.
     *
     * @param array<int,array{kode_barang:string,jumlah:int}> $items
     */
    public function retur(PesananPembelian $pesanan, array $items, string $alasan, array $pelaku): ReturSupplier
    {
        return DB::transaction(function () use ($pesanan, $items, $alasan, $pelaku) {
            $p = $this->kunci($pesanan);
            if (! in_array($p->status, [PesananPembelian::DITERIMA_SEBAGIAN, PesananPembelian::SELESAI], true)) {
                throw new PembelianKonflik("Pesanan {$p->nomor} berstatus {$p->status}; retur hanya untuk pesanan yang sudah menerima barang.");
            }

            $baris = $this->barisPesanan($p);
            foreach ($items as $i => $item) {
                $b = $baris->get($item['kode_barang']);
                if (! $b) {
                    throw ValidationException::withMessages(["items.{$i}.kode_barang" => ["Barang {$item['kode_barang']} tidak ada di pesanan {$p->nomor}."]]);
                }
                $bisa = (int) $b->jumlah_diterima - (int) $b->jumlah_diretur;
                if ($item['jumlah'] > $bisa) {
                    throw ValidationException::withMessages(["items.{$i}.jumlah" => ["Jumlah retur melebihi barang yang diterima untuk {$item['kode_barang']} (dapat diretur {$bisa})."]]);
                }
            }

            $oleh = $pelaku['oleh'] ?? 'tidak-diketahui';
            $r = ReturSupplier::create([
                'nomor' => sprintf('RTR-%04d', ((int) ReturSupplier::max('id')) + 1),
                'pesanan_pembelian_id' => $p->id,
                'alasan' => $alasan,
                'dibuat_oleh' => $oleh,
            ]);

            foreach ($this->urutkan($items) as $item) {
                $b = $baris->get($item['kode_barang']);
                ReturSupplierItem::create(['retur_supplier_id' => $r->id, 'barang_id' => $b->barang_id, 'jumlah' => $item['jumlah']]);
                $b->increment('jumlah_diretur', $item['jumlah']);
                // Melempar StokTidakCukup bila barang sudah terpakai; seluruh transaksi dibatalkan.
                $this->stok->terapkan($item['kode_barang'], -$item['jumlah'], 'retur_supplier', $pelaku);
            }

            Outbox::catat('ReturSupplierDibuat', 'retur.dibuat', $this->payload($p, [
                'retur' => $r->nomor,
                'alasan' => $alasan,
                'diretur' => $items,
                'dibuat_oleh' => $oleh,
            ]));
            Audit::catat($pelaku, 'retur.dibuat', 'retur', $r->nomor, "Retur atas {$p->nomor}: {$alasan}", ['pesanan' => $p->nomor, 'items' => $items]);

            return $r->refresh();
        });
    }

    private function kunci(PesananPembelian $pesanan): PesananPembelian
    {
        return PesananPembelian::where('id', $pesanan->id)->lockForUpdate()->firstOrFail();
    }

    /** Baris pesanan terkunci, diindeks menurut kode barang. */
    private function barisPesanan(PesananPembelian $p)
    {
        return PesananPembelianItem::where('pesanan_pembelian_id', $p->id)
            ->with('barang')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn ($i) => $i->barang->kode);
    }

    /** Urut menurut kode barang agar urutan penguncian stok konsisten (mencegah deadlock). */
    private function urutkan(array $items): array
    {
        usort($items, fn ($a, $b) => strcmp($a['kode_barang'], $b['kode_barang']));

        return $items;
    }

    private function payload(PesananPembelian $p, array $tambahan = []): array
    {
        $p->load('supplier', 'items.barang');

        return array_merge([
            'nomor' => $p->nomor,
            'status' => $p->status,
            'supplier' => ['kode' => $p->supplier->kode, 'nama' => $p->supplier->nama],
            'items' => $p->items->map(fn ($i) => [
                'kode_barang' => $i->barang->kode,
                'jumlah_dipesan' => (int) $i->jumlah_dipesan,
                'jumlah_diterima' => (int) $i->jumlah_diterima,
                'jumlah_diretur' => (int) $i->jumlah_diretur,
                'harga_satuan' => (int) $i->harga_satuan,
            ])->all(),
            'terjadi_pada' => now()->toIso8601String(),
        ], $tambahan);
    }
}
