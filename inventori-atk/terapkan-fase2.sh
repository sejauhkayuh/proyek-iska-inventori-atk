#!/usr/bin/env bash
# Fase 2: pembelian, penerimaan, dan retur ke supplier.
# Jalankan dari folder proyek:  bash terapkan-fase2.sh
# Aman dijalankan ulang: berkas yang sudah ada dilewati, route tidak ditambahkan dua kali.
set -euo pipefail

[ -f artisan ] || { echo "Jalankan dari folder proyek Laravel (yang berisi berkas artisan)."; exit 1; }
[ -f app/Services/StokService.php ] || { echo "StokService tidak ditemukan; pastikan Fase 1 sudah diterapkan."; exit 1; }
[ -f routes/api.php ] || { echo "routes/api.php tidak ditemukan."; exit 1; }
command -v python3 >/dev/null || { echo "python3 diperlukan untuk menambah route."; exit 1; }

tulis() {
  local path="$1"
  if [ -e "$path" ]; then
    echo "lewati (sudah ada): $path"
    cat >/dev/null
  else
    mkdir -p "$(dirname "$path")"
    cat >"$path"
    echo "tulis             : $path"
  fi
}

tulis database/migrations/2026_12_18_000001_buat_tabel_pembelian.php <<'FASE2_EOF'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 (aditif): pembelian, penerimaan barang, dan retur ke supplier.
 * Tidak mengubah atau menghapus tabel yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pesanan_pembelian', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 20)->unique();
            $table->foreignId('supplier_id')->constrained('supplier');
            $table->string('status', 20)->index();
            $table->string('catatan', 255)->nullable();
            $table->string('dibuat_oleh', 120);
            $table->string('dipesan_oleh', 120)->nullable();
            $table->timestamp('dipesan_pada')->nullable();
            $table->string('dibatalkan_oleh', 120)->nullable();
            $table->timestamps();
        });

        Schema::create('pesanan_pembelian_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pesanan_pembelian_id')->constrained('pesanan_pembelian')->cascadeOnDelete();
            $table->foreignId('barang_id')->constrained('barang');
            $table->unsignedInteger('jumlah_dipesan');
            $table->unsignedInteger('jumlah_diterima')->default(0);
            $table->unsignedInteger('jumlah_diretur')->default(0);
            $table->unsignedBigInteger('harga_satuan')->default(0);
            $table->unique(['pesanan_pembelian_id', 'barang_id']);
        });

        Schema::create('penerimaan', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 20)->unique();
            $table->foreignId('pesanan_pembelian_id')->constrained('pesanan_pembelian');
            $table->string('no_surat_jalan', 60)->nullable();
            $table->string('catatan', 255)->nullable();
            $table->string('diterima_oleh', 120);
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('penerimaan_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('penerimaan_id')->constrained('penerimaan')->cascadeOnDelete();
            $table->foreignId('barang_id')->constrained('barang');
            $table->unsignedInteger('jumlah');
        });

        Schema::create('retur_supplier', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 20)->unique();
            $table->foreignId('pesanan_pembelian_id')->constrained('pesanan_pembelian');
            $table->string('alasan', 255);
            $table->string('dibuat_oleh', 120);
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('retur_supplier_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retur_supplier_id')->constrained('retur_supplier')->cascadeOnDelete();
            $table->foreignId('barang_id')->constrained('barang');
            $table->unsignedInteger('jumlah');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retur_supplier_item');
        Schema::dropIfExists('retur_supplier');
        Schema::dropIfExists('penerimaan_item');
        Schema::dropIfExists('penerimaan');
        Schema::dropIfExists('pesanan_pembelian_item');
        Schema::dropIfExists('pesanan_pembelian');
    }
};
FASE2_EOF

tulis app/Models/PesananPembelian.php <<'FASE2_EOF'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Status: draf -> dipesan -> diterima_sebagian -> selesai; draf/dipesan -> dibatalkan.
 */
class PesananPembelian extends Model
{
    public const DRAF = 'draf';
    public const DIPESAN = 'dipesan';
    public const DITERIMA_SEBAGIAN = 'diterima_sebagian';
    public const SELESAI = 'selesai';
    public const DIBATALKAN = 'dibatalkan';

    protected $table = 'pesanan_pembelian';

    protected $fillable = [
        'nomor', 'supplier_id', 'status', 'catatan',
        'dibuat_oleh', 'dipesan_oleh', 'dipesan_pada', 'dibatalkan_oleh',
    ];

    protected $casts = ['dipesan_pada' => 'datetime'];

    public function getRouteKeyName(): string
    {
        return 'nomor';
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PesananPembelianItem::class, 'pesanan_pembelian_id');
    }

    public function penerimaan(): HasMany
    {
        return $this->hasMany(Penerimaan::class, 'pesanan_pembelian_id');
    }

    public function retur(): HasMany
    {
        return $this->hasMany(ReturSupplier::class, 'pesanan_pembelian_id');
    }
}
FASE2_EOF

tulis app/Models/PesananPembelianItem.php <<'FASE2_EOF'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PesananPembelianItem extends Model
{
    protected $table = 'pesanan_pembelian_item';

    public $timestamps = false;

    protected $fillable = [
        'pesanan_pembelian_id', 'barang_id',
        'jumlah_dipesan', 'jumlah_diterima', 'jumlah_diretur', 'harga_satuan',
    ];

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'barang_id');
    }
}
FASE2_EOF

tulis app/Models/Penerimaan.php <<'FASE2_EOF'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Penerimaan extends Model
{
    protected $table = 'penerimaan';

    public $timestamps = false;

    protected $fillable = ['nomor', 'pesanan_pembelian_id', 'no_surat_jalan', 'catatan', 'diterima_oleh'];

    protected $casts = ['created_at' => 'datetime'];

    public function getRouteKeyName(): string
    {
        return 'nomor';
    }

    public function pesanan(): BelongsTo
    {
        return $this->belongsTo(PesananPembelian::class, 'pesanan_pembelian_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PenerimaanItem::class, 'penerimaan_id');
    }
}
FASE2_EOF

tulis app/Models/PenerimaanItem.php <<'FASE2_EOF'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PenerimaanItem extends Model
{
    protected $table = 'penerimaan_item';

    public $timestamps = false;

    protected $fillable = ['penerimaan_id', 'barang_id', 'jumlah'];

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'barang_id');
    }
}
FASE2_EOF

tulis app/Models/ReturSupplier.php <<'FASE2_EOF'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReturSupplier extends Model
{
    protected $table = 'retur_supplier';

    public $timestamps = false;

    protected $fillable = ['nomor', 'pesanan_pembelian_id', 'alasan', 'dibuat_oleh'];

    protected $casts = ['created_at' => 'datetime'];

    public function getRouteKeyName(): string
    {
        return 'nomor';
    }

    public function pesanan(): BelongsTo
    {
        return $this->belongsTo(PesananPembelian::class, 'pesanan_pembelian_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReturSupplierItem::class, 'retur_supplier_id');
    }
}
FASE2_EOF

tulis app/Models/ReturSupplierItem.php <<'FASE2_EOF'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReturSupplierItem extends Model
{
    protected $table = 'retur_supplier_item';

    public $timestamps = false;

    protected $fillable = ['retur_supplier_id', 'barang_id', 'jumlah'];

    public function barang(): BelongsTo
    {
        return $this->belongsTo(Barang::class, 'barang_id');
    }
}
FASE2_EOF

tulis app/Exceptions/PembelianKonflik.php <<'FASE2_EOF'
<?php

namespace App\Exceptions;

use App\Support\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Operasi pembelian tidak sesuai status dokumen saat ini (HTTP 409, Problem Details).
 */
class PembelianKonflik extends RuntimeException
{
    public function render(Request $request): JsonResponse
    {
        return Problem::response(
            409,
            'konflik-pembelian',
            'Status dokumen tidak mengizinkan operasi ini',
            $this->getMessage(),
            '/'.$request->path(),
        );
    }
}
FASE2_EOF

tulis app/Services/PembelianService.php <<'FASE2_EOF'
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
FASE2_EOF

tulis app/Http/Resources/PesananPembelianResource.php <<'FASE2_EOF'
<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PesananPembelianResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $items = $this->relationLoaded('items')
            ? $this->items->map(fn ($i) => [
                'kode_barang' => $i->barang->kode,
                'nama' => $i->barang->nama,
                'satuan' => $i->barang->satuan,
                'jumlah_dipesan' => (int) $i->jumlah_dipesan,
                'jumlah_diterima' => (int) $i->jumlah_diterima,
                'jumlah_diretur' => (int) $i->jumlah_diretur,
                'harga_satuan' => (int) $i->harga_satuan,
                'subtotal' => (int) $i->jumlah_dipesan * (int) $i->harga_satuan,
            ])->values()
            : null;

        return [
            'nomor' => $this->nomor,
            'status' => $this->status,
            'supplier' => $this->relationLoaded('supplier')
                ? ['id' => $this->supplier->id, 'kode' => $this->supplier->kode, 'nama' => $this->supplier->nama]
                : null,
            'catatan' => $this->catatan,
            'dibuat_oleh' => $this->dibuat_oleh,
            'dibuat_pada' => $this->created_at?->toIso8601String(),
            'dipesan_oleh' => $this->dipesan_oleh,
            'dipesan_pada' => $this->dipesan_pada?->toIso8601String(),
            'dibatalkan_oleh' => $this->dibatalkan_oleh,
            'items' => $items,
            'total' => $items === null ? null : $items->sum('subtotal'),
        ];
    }
}
FASE2_EOF

tulis app/Http/Resources/PenerimaanResource.php <<'FASE2_EOF'
<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PenerimaanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'nomor' => $this->nomor,
            'pesanan' => $this->relationLoaded('pesanan') ? $this->pesanan->nomor : null,
            'no_surat_jalan' => $this->no_surat_jalan,
            'catatan' => $this->catatan,
            'diterima_oleh' => $this->diterima_oleh,
            'diterima_pada' => $this->created_at?->toIso8601String(),
            'items' => $this->relationLoaded('items')
                ? $this->items->map(fn ($i) => [
                    'kode_barang' => $i->barang->kode,
                    'nama' => $i->barang->nama,
                    'satuan' => $i->barang->satuan,
                    'jumlah' => (int) $i->jumlah,
                ])->values()
                : null,
        ];
    }
}
FASE2_EOF

tulis app/Http/Resources/ReturSupplierResource.php <<'FASE2_EOF'
<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReturSupplierResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'nomor' => $this->nomor,
            'pesanan' => $this->relationLoaded('pesanan') ? $this->pesanan->nomor : null,
            'alasan' => $this->alasan,
            'dibuat_oleh' => $this->dibuat_oleh,
            'dibuat_pada' => $this->created_at?->toIso8601String(),
            'items' => $this->relationLoaded('items')
                ? $this->items->map(fn ($i) => [
                    'kode_barang' => $i->barang->kode,
                    'nama' => $i->barang->nama,
                    'satuan' => $i->barang->satuan,
                    'jumlah' => (int) $i->jumlah,
                ])->values()
                : null,
        ];
    }
}
FASE2_EOF

tulis app/Http/Controllers/Api/PembelianController.php <<'FASE2_EOF'
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PesananPembelianResource;
use App\Models\PesananPembelian;
use App\Services\PembelianService;
use App\Support\Pelaku;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PembelianController extends Controller
{
    public function __construct(private readonly PembelianService $service)
    {
    }

    /** Daftar pesanan pembelian, terbaru dahulu. Filter: ?status= dan ?supplier_id=. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = PesananPembelian::with(['supplier', 'items.barang'])->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }
        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', (int) $request->query('supplier_id'));
        }

        return PesananPembelianResource::collection($query->limit(200)->get());
    }

    public function show(PesananPembelian $pesanan): PesananPembelianResource
    {
        return new PesananPembelianResource($pesanan->load('supplier', 'items.barang'));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:supplier,id'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.kode_barang' => ['required', 'string', 'distinct', 'exists:barang,kode'],
            'items.*.jumlah' => ['required', 'integer', 'min:1'],
            'items.*.harga_satuan' => ['nullable', 'integer', 'min:0'],
        ]);

        $pesanan = $this->service->buat((int) $data['supplier_id'], $data['items'], $data['catatan'] ?? null, Pelaku::dari($request));

        return (new PesananPembelianResource($pesanan->load('supplier', 'items.barang')))
            ->response()
            ->setStatusCode(201)
            ->header('Location', url('/api/v1/pembelian/'.$pesanan->nomor));
    }

    public function pesan(Request $request, PesananPembelian $pesanan): PesananPembelianResource
    {
        $hasil = $this->service->pesan($pesanan, Pelaku::dari($request));

        return new PesananPembelianResource($hasil->load('supplier', 'items.barang'));
    }

    public function batalkan(Request $request, PesananPembelian $pesanan): PesananPembelianResource
    {
        $hasil = $this->service->batalkan($pesanan, Pelaku::dari($request));

        return new PesananPembelianResource($hasil->load('supplier', 'items.barang'));
    }
}
FASE2_EOF

tulis app/Http/Controllers/Api/PenerimaanController.php <<'FASE2_EOF'
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PenerimaanResource;
use App\Models\Penerimaan;
use App\Models\PesananPembelian;
use App\Services\PembelianService;
use App\Support\Pelaku;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PenerimaanController extends Controller
{
    public function __construct(private readonly PembelianService $service)
    {
    }

    /** Daftar penerimaan, terbaru dahulu. Filter: ?pesanan=PO-0001. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Penerimaan::with(['pesanan', 'items.barang'])->orderByDesc('id');

        if ($request->filled('pesanan')) {
            $query->whereHas('pesanan', fn ($w) => $w->where('nomor', (string) $request->query('pesanan')));
        }

        return PenerimaanResource::collection($query->limit(200)->get());
    }

    public function show(Penerimaan $penerimaan): PenerimaanResource
    {
        return new PenerimaanResource($penerimaan->load('pesanan', 'items.barang'));
    }

    public function store(Request $request, PesananPembelian $pesanan): JsonResponse
    {
        $data = $request->validate([
            'no_surat_jalan' => ['nullable', 'string', 'max:60'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.kode_barang' => ['required', 'string', 'distinct'],
            'items.*.jumlah' => ['required', 'integer', 'min:1'],
        ]);

        $penerimaan = $this->service->terima(
            $pesanan,
            $data['items'],
            $data['no_surat_jalan'] ?? null,
            $data['catatan'] ?? null,
            Pelaku::dari($request),
        );

        return (new PenerimaanResource($penerimaan->load('pesanan', 'items.barang')))
            ->response()
            ->setStatusCode(201)
            ->header('Location', url('/api/v1/penerimaan/'.$penerimaan->nomor));
    }
}
FASE2_EOF

tulis app/Http/Controllers/Api/ReturSupplierController.php <<'FASE2_EOF'
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReturSupplierResource;
use App\Models\PesananPembelian;
use App\Models\ReturSupplier;
use App\Services\PembelianService;
use App\Support\Pelaku;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReturSupplierController extends Controller
{
    public function __construct(private readonly PembelianService $service)
    {
    }

    /** Daftar retur ke supplier, terbaru dahulu. Filter: ?pesanan=PO-0001. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = ReturSupplier::with(['pesanan', 'items.barang'])->orderByDesc('id');

        if ($request->filled('pesanan')) {
            $query->whereHas('pesanan', fn ($w) => $w->where('nomor', (string) $request->query('pesanan')));
        }

        return ReturSupplierResource::collection($query->limit(200)->get());
    }

    public function show(ReturSupplier $retur): ReturSupplierResource
    {
        return new ReturSupplierResource($retur->load('pesanan', 'items.barang'));
    }

    public function store(Request $request, PesananPembelian $pesanan): JsonResponse
    {
        $data = $request->validate([
            'alasan' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.kode_barang' => ['required', 'string', 'distinct'],
            'items.*.jumlah' => ['required', 'integer', 'min:1'],
        ]);

        $retur = $this->service->retur($pesanan, $data['items'], $data['alasan'], Pelaku::dari($request));

        return (new ReturSupplierResource($retur->load('pesanan', 'items.barang')))
            ->response()
            ->setStatusCode(201)
            ->header('Location', url('/api/v1/retur/'.$retur->nomor));
    }
}
FASE2_EOF

tulis tests/Feature/PembelianTest.php <<'FASE2_EOF'
<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifikasiJwt;
use App\Models\Barang;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Fase 2: pembelian -> penerimaan -> retur.
 * Autentikasi dilewati (pemanggil dianggap boleh semuanya, lihat App\Support\Pelaku).
 */
class PembelianTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifikasiJwt::class);

        $this->supplier = Supplier::create(['kode' => 'SUP-001', 'nama' => 'CV Maju Jaya', 'aktif' => true]);
        Barang::create([
            'kode' => 'ATK-001', 'nama' => 'Pulpen', 'satuan' => config('atk.satuan')[0] ?? 'pcs',
            'stok' => 0, 'stok_minimum' => 5, 'aktif' => true,
        ]);
    }

    private function buatPesanan(int $jumlah = 10): string
    {
        $res = $this->postJson('/api/v1/pembelian', [
            'supplier_id' => $this->supplier->id,
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => $jumlah, 'harga_satuan' => 2500]],
        ]);
        $res->assertCreated()->assertJsonPath('data.status', 'draf')->assertJsonPath('data.total', $jumlah * 2500);

        return $res->json('data.nomor');
    }

    private function pesan(string $nomor): void
    {
        $this->postJson("/api/v1/pembelian/{$nomor}/pemesanan")->assertOk()->assertJsonPath('data.status', 'dipesan');
    }

    private function stok(): int
    {
        return (int) Barang::where('kode', 'ATK-001')->value('stok');
    }

    public function test_alur_lengkap_penerimaan_sebagian_lalu_selesai_menambah_stok(): void
    {
        $nomor = $this->buatPesanan(10);
        $this->pesan($nomor);

        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'no_surat_jalan' => 'SJ-123',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 6]],
        ])->assertCreated()->assertJsonPath('data.pesanan', $nomor);

        $this->assertSame(6, $this->stok());
        $this->getJson("/api/v1/pembelian/{$nomor}")->assertJsonPath('data.status', 'diterima_sebagian');

        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 4]],
        ])->assertCreated();

        $this->assertSame(10, $this->stok());
        $this->getJson("/api/v1/pembelian/{$nomor}")
            ->assertJsonPath('data.status', 'selesai')
            ->assertJsonPath('data.items.0.jumlah_diterima', 10);

        $this->assertSame(2, DB::table('riwayat_stok')->where('alasan', 'barang_masuk')->count());
        $this->assertSame(1, DB::table('outbox')->where('routing_key', 'pembelian.dipesan')->count());
        $this->assertSame(2, DB::table('outbox')->where('routing_key', 'pembelian.diterima')->count());
        $this->assertSame(2, DB::table('audit_log')->where('aksi', 'penerimaan.dibuat')->count());
        $this->getJson('/api/v1/penerimaan?pesanan='.$nomor)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_penerimaan_tidak_boleh_melebihi_sisa_pesanan(): void
    {
        $nomor = $this->buatPesanan(5);
        $this->pesan($nomor);

        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 6]],
        ])->assertStatus(422);

        $this->assertSame(0, $this->stok());
        $this->assertSame(0, DB::table('penerimaan')->count());
    }

    public function test_penerimaan_sebelum_dipesan_ditolak_dengan_409(): void
    {
        $nomor = $this->buatPesanan(5);

        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 1]],
        ])->assertStatus(409);

        $this->assertSame(0, $this->stok());
    }

    public function test_pesanan_draf_dan_dipesan_dapat_dibatalkan_tetapi_tidak_setelah_ada_penerimaan(): void
    {
        $draf = $this->buatPesanan(5);
        $this->postJson("/api/v1/pembelian/{$draf}/pembatalan")->assertOk()->assertJsonPath('data.status', 'dibatalkan');

        $nomor = $this->buatPesanan(5);
        $this->pesan($nomor);
        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 2]],
        ])->assertCreated();

        $this->postJson("/api/v1/pembelian/{$nomor}/pembatalan")->assertStatus(409);
    }

    public function test_retur_mengurangi_stok_dan_tercatat_di_buku_transaksi_dan_audit(): void
    {
        $nomor = $this->buatPesanan(10);
        $this->pesan($nomor);
        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 10]],
        ])->assertCreated();

        $this->postJson("/api/v1/pembelian/{$nomor}/retur", [
            'alasan' => 'Barang rusak',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 3]],
        ])->assertCreated()->assertJsonPath('data.pesanan', $nomor);

        $this->assertSame(7, $this->stok());
        $this->assertSame(1, DB::table('riwayat_stok')->where('alasan', 'retur_supplier')->where('perubahan', -3)->count());
        $this->assertSame(1, DB::table('outbox')->where('routing_key', 'retur.dibuat')->count());
        $this->assertSame(1, DB::table('audit_log')->where('aksi', 'retur.dibuat')->count());
        $this->getJson("/api/v1/pembelian/{$nomor}")->assertJsonPath('data.items.0.jumlah_diretur', 3);
    }

    public function test_retur_tidak_boleh_melebihi_barang_yang_diterima(): void
    {
        $nomor = $this->buatPesanan(10);
        $this->pesan($nomor);
        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 4]],
        ])->assertCreated();

        $this->postJson("/api/v1/pembelian/{$nomor}/retur", [
            'alasan' => 'Salah kirim',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 5]],
        ])->assertStatus(422);

        $this->assertSame(4, $this->stok());
    }

    public function test_retur_gagal_bila_stok_sudah_terpakai_dan_tidak_mengubah_apa_pun(): void
    {
        $nomor = $this->buatPesanan(10);
        $this->pesan($nomor);
        $this->postJson("/api/v1/pembelian/{$nomor}/penerimaan", [
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 10]],
        ])->assertCreated();

        // 9 unit sudah keluar (mis. diserahkan ke departemen), tersisa 1.
        $this->postJson('/api/v1/barang/ATK-001/penyesuaian-stok', ['perubahan' => -9, 'alasan' => 'barang_keluar'])->assertOk();

        $res = $this->postJson("/api/v1/pembelian/{$nomor}/retur", [
            'alasan' => 'Barang rusak',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 3]],
        ]);
        $res->assertClientError();

        $this->assertSame(1, $this->stok());
        $this->assertSame(0, DB::table('retur_supplier')->count());
        $this->getJson("/api/v1/pembelian/{$nomor}")->assertJsonPath('data.items.0.jumlah_diretur', 0);
    }

    public function test_retur_sebelum_ada_penerimaan_ditolak_dengan_409(): void
    {
        $nomor = $this->buatPesanan(5);
        $this->pesan($nomor);

        $this->postJson("/api/v1/pembelian/{$nomor}/retur", [
            'alasan' => 'Tes',
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 1]],
        ])->assertStatus(409);
    }

    public function test_supplier_nonaktif_tidak_dapat_dipakai_membuat_pesanan(): void
    {
        DB::table('supplier')->where('id', $this->supplier->id)->update(['aktif' => false]);

        $this->postJson('/api/v1/pembelian', [
            'supplier_id' => $this->supplier->id,
            'items' => [['kode_barang' => 'ATK-001', 'jumlah' => 1]],
        ])->assertStatus(422);
    }
}
FASE2_EOF

tulis docs/fase2-pembelian.md <<'FASE2_EOF'
# Fase 2: Pembelian, Penerimaan, dan Retur

Fase 2 melengkapi siklus persediaan: barang masuk dari supplier (pembelian dan penerimaan), selain barang keluar ke
departemen (permintaan ATK, Fase 1). Semua perubahan stok tetap lewat `StokService`, sehingga selalu punya jejak di
buku transaksi (`riwayat_stok`), audit log, dan outbox.

## Status pesanan pembelian

```
draf --pemesanan--> dipesan --penerimaan--> diterima_sebagian --penerimaan--> selesai
 |                    |
 +----pembatalan------+--> dibatalkan        (hanya bila belum ada barang diterima)

diterima_sebagian / selesai --retur--> (status tidak berubah; stok berkurang)
```

## Endpoint (`/api/v1`)

| Metode | Path | Scope | Keterangan |
|---|---|---|---|
| GET | `/pembelian`, `/pembelian/{nomor}` | `atk:laporan` | Daftar dan detail pesanan. Filter `?status=`, `?supplier_id=` |
| POST | `/pembelian` | `atk:kelola` | Buat pesanan (status draf) |
| POST | `/pembelian/{nomor}/pemesanan` | `atk:kelola` | draf menjadi dipesan |
| POST | `/pembelian/{nomor}/pembatalan` | `atk:kelola` | Batalkan draf atau dipesan |
| POST | `/pembelian/{nomor}/penerimaan` | `atk:kelola` | Catat barang datang, stok bertambah |
| GET | `/penerimaan`, `/penerimaan/{nomor}` | `atk:laporan` | Daftar dan detail penerimaan. Filter `?pesanan=` |
| POST | `/pembelian/{nomor}/retur` | `atk:kelola` | Retur ke supplier, stok berkurang |
| GET | `/retur`, `/retur/{nomor}` | `atk:laporan` | Daftar dan detail retur. Filter `?pesanan=` |

Tidak ada scope baru, jadi konfigurasi Keycloak tidak perlu diubah.

## Aturan bisnis

- Pesanan hanya boleh ke supplier aktif, berisi barang aktif, tanpa barang ganda.
- Penerimaan per barang tidak boleh melebihi sisa pesanan; penerimaan parsial diperbolehkan.
- Retur per barang tidak boleh melebihi (diterima dikurangi sudah diretur), dan stok harus cukup (barang yang sudah
  diserahkan ke departemen tidak bisa diretur). Bila gagal, seluruh transaksi dibatalkan.
- Pelanggaran status dokumen menghasilkan 409 (`konflik-pembelian`); data tidak valid menghasilkan 422.

## Event outbox (RabbitMQ)

| Routing key | Jenis | Kapan |
|---|---|---|
| `pembelian.dipesan` | PembelianDipesan | Pesanan dikirim ke supplier |
| `pembelian.dibatalkan` | PembelianDibatalkan | Pesanan yang sudah dipesan dibatalkan |
| `pembelian.diterima` | BarangDiterima | Penerimaan dicatat |
| `retur.dibuat` | ReturSupplierDibuat | Retur dicatat |
| `stok.barang_masuk` / `stok.retur_supplier` | StokDisesuaikan | Dari `StokService`, tiap perubahan stok |

Alasan stok baru di buku transaksi: `retur_supplier` (penerimaan memakai alasan yang sudah ada, `barang_masuk`).
FASE2_EOF

tulis docs/openapi-fase2.yaml <<'FASE2_EOF'
# Fragmen OpenAPI untuk Fase 2. Gabungkan isi "paths" dan "components.schemas" ke openapi.yaml.
paths:
  /v1/pembelian:
    get:
      summary: Daftar pesanan pembelian
      security: [{ bearerAuth: [atk:laporan] }]
      parameters:
        - { name: status, in: query, schema: { type: string, enum: [draf, dipesan, diterima_sebagian, selesai, dibatalkan] } }
        - { name: supplier_id, in: query, schema: { type: integer } }
      responses:
        '200': { description: Daftar pesanan, content: { application/json: { schema: { type: object, properties: { data: { type: array, items: { $ref: '#/components/schemas/PesananPembelian' } } } } } } }
    post:
      summary: Buat pesanan pembelian (status draf)
      security: [{ bearerAuth: [atk:kelola] }]
      requestBody:
        required: true
        content: { application/json: { schema: { $ref: '#/components/schemas/PesananPembelianBaru' } } }
      responses:
        '201': { description: Pesanan dibuat, content: { application/json: { schema: { $ref: '#/components/schemas/PesananPembelianResponse' } } } }
        '422': { description: Data tidak valid, content: { application/problem+json: {} } }
  /v1/pembelian/{nomor}:
    get:
      summary: Detail pesanan pembelian
      security: [{ bearerAuth: [atk:laporan] }]
      parameters: [{ $ref: '#/components/parameters/NomorPesanan' }]
      responses:
        '200': { description: Detail pesanan, content: { application/json: { schema: { $ref: '#/components/schemas/PesananPembelianResponse' } } } }
        '404': { description: Tidak ditemukan }
  /v1/pembelian/{nomor}/pemesanan:
    post:
      summary: Kirim pesanan ke supplier (draf menjadi dipesan)
      security: [{ bearerAuth: [atk:kelola] }]
      parameters: [{ $ref: '#/components/parameters/NomorPesanan' }]
      responses:
        '200': { description: Pesanan dipesan, content: { application/json: { schema: { $ref: '#/components/schemas/PesananPembelianResponse' } } } }
        '409': { description: Status tidak mengizinkan, content: { application/problem+json: {} } }
  /v1/pembelian/{nomor}/pembatalan:
    post:
      summary: Batalkan pesanan (draf atau dipesan, belum ada penerimaan)
      security: [{ bearerAuth: [atk:kelola] }]
      parameters: [{ $ref: '#/components/parameters/NomorPesanan' }]
      responses:
        '200': { description: Pesanan dibatalkan, content: { application/json: { schema: { $ref: '#/components/schemas/PesananPembelianResponse' } } } }
        '409': { description: Status tidak mengizinkan, content: { application/problem+json: {} } }
  /v1/pembelian/{nomor}/penerimaan:
    post:
      summary: Catat penerimaan barang (stok bertambah)
      security: [{ bearerAuth: [atk:kelola] }]
      parameters: [{ $ref: '#/components/parameters/NomorPesanan' }]
      requestBody:
        required: true
        content: { application/json: { schema: { $ref: '#/components/schemas/PenerimaanBaru' } } }
      responses:
        '201': { description: Penerimaan dicatat, content: { application/json: { schema: { $ref: '#/components/schemas/PenerimaanResponse' } } } }
        '409': { description: Status pesanan tidak mengizinkan, content: { application/problem+json: {} } }
        '422': { description: Jumlah melebihi sisa pesanan atau data tidak valid, content: { application/problem+json: {} } }
  /v1/pembelian/{nomor}/retur:
    post:
      summary: Retur barang ke supplier (stok berkurang)
      security: [{ bearerAuth: [atk:kelola] }]
      parameters: [{ $ref: '#/components/parameters/NomorPesanan' }]
      requestBody:
        required: true
        content: { application/json: { schema: { $ref: '#/components/schemas/ReturBaru' } } }
      responses:
        '201': { description: Retur dicatat, content: { application/json: { schema: { $ref: '#/components/schemas/ReturResponse' } } } }
        '409': { description: Status pesanan atau stok tidak mengizinkan, content: { application/problem+json: {} } }
        '422': { description: Jumlah melebihi barang yang diterima atau data tidak valid, content: { application/problem+json: {} } }
  /v1/penerimaan:
    get:
      summary: Daftar penerimaan barang
      security: [{ bearerAuth: [atk:laporan] }]
      parameters: [{ name: pesanan, in: query, schema: { type: string, example: PO-0001 } }]
      responses:
        '200': { description: Daftar penerimaan, content: { application/json: { schema: { type: object, properties: { data: { type: array, items: { $ref: '#/components/schemas/Penerimaan' } } } } } } }
  /v1/penerimaan/{nomor}:
    get:
      summary: Detail penerimaan
      security: [{ bearerAuth: [atk:laporan] }]
      parameters: [{ name: nomor, in: path, required: true, schema: { type: string, example: TRM-0001 } }]
      responses:
        '200': { description: Detail penerimaan, content: { application/json: { schema: { $ref: '#/components/schemas/PenerimaanResponse' } } } }
  /v1/retur:
    get:
      summary: Daftar retur ke supplier
      security: [{ bearerAuth: [atk:laporan] }]
      parameters: [{ name: pesanan, in: query, schema: { type: string, example: PO-0001 } }]
      responses:
        '200': { description: Daftar retur, content: { application/json: { schema: { type: object, properties: { data: { type: array, items: { $ref: '#/components/schemas/ReturSupplier' } } } } } } }
  /v1/retur/{nomor}:
    get:
      summary: Detail retur
      security: [{ bearerAuth: [atk:laporan] }]
      parameters: [{ name: nomor, in: path, required: true, schema: { type: string, example: RTR-0001 } }]
      responses:
        '200': { description: Detail retur, content: { application/json: { schema: { $ref: '#/components/schemas/ReturResponse' } } } }
components:
  parameters:
    NomorPesanan: { name: nomor, in: path, required: true, schema: { type: string, example: PO-0001 } }
  schemas:
    ItemJumlah:
      type: object
      required: [kode_barang, jumlah]
      properties:
        kode_barang: { type: string, example: ATK-001 }
        jumlah: { type: integer, minimum: 1 }
    PesananPembelianBaru:
      type: object
      required: [supplier_id, items]
      properties:
        supplier_id: { type: integer }
        catatan: { type: string, maxLength: 255 }
        items:
          type: array
          minItems: 1
          items:
            allOf:
              - $ref: '#/components/schemas/ItemJumlah'
              - type: object
                properties: { harga_satuan: { type: integer, minimum: 0, description: Rupiah per satuan } }
    PenerimaanBaru:
      type: object
      required: [items]
      properties:
        no_surat_jalan: { type: string, maxLength: 60 }
        catatan: { type: string, maxLength: 255 }
        items: { type: array, minItems: 1, items: { $ref: '#/components/schemas/ItemJumlah' } }
    ReturBaru:
      type: object
      required: [alasan, items]
      properties:
        alasan: { type: string, maxLength: 255 }
        items: { type: array, minItems: 1, items: { $ref: '#/components/schemas/ItemJumlah' } }
    PesananPembelian:
      type: object
      properties:
        nomor: { type: string, example: PO-0001 }
        status: { type: string, enum: [draf, dipesan, diterima_sebagian, selesai, dibatalkan] }
        supplier: { type: object, properties: { id: { type: integer }, kode: { type: string }, nama: { type: string } } }
        catatan: { type: string, nullable: true }
        dibuat_oleh: { type: string }
        dibuat_pada: { type: string, format: date-time }
        dipesan_oleh: { type: string, nullable: true }
        dipesan_pada: { type: string, format: date-time, nullable: true }
        dibatalkan_oleh: { type: string, nullable: true }
        total: { type: integer }
        items:
          type: array
          items:
            type: object
            properties:
              kode_barang: { type: string }
              nama: { type: string }
              satuan: { type: string }
              jumlah_dipesan: { type: integer }
              jumlah_diterima: { type: integer }
              jumlah_diretur: { type: integer }
              harga_satuan: { type: integer }
              subtotal: { type: integer }
    PesananPembelianResponse:
      type: object
      properties: { data: { $ref: '#/components/schemas/PesananPembelian' } }
    Penerimaan:
      type: object
      properties:
        nomor: { type: string, example: TRM-0001 }
        pesanan: { type: string, example: PO-0001 }
        no_surat_jalan: { type: string, nullable: true }
        catatan: { type: string, nullable: true }
        diterima_oleh: { type: string }
        diterima_pada: { type: string, format: date-time }
        items: { type: array, items: { type: object, properties: { kode_barang: { type: string }, nama: { type: string }, satuan: { type: string }, jumlah: { type: integer } } } }
    PenerimaanResponse:
      type: object
      properties: { data: { $ref: '#/components/schemas/Penerimaan' } }
    ReturSupplier:
      type: object
      properties:
        nomor: { type: string, example: RTR-0001 }
        pesanan: { type: string, example: PO-0001 }
        alasan: { type: string }
        dibuat_oleh: { type: string }
        dibuat_pada: { type: string, format: date-time }
        items: { type: array, items: { type: object, properties: { kode_barang: { type: string }, nama: { type: string }, satuan: { type: string }, jumlah: { type: integer } } } }
    ReturResponse:
      type: object
      properties: { data: { $ref: '#/components/schemas/ReturSupplier' } }
FASE2_EOF

# --- Route: ditambahkan ke routes/api.php ---
if grep -q "PembelianController" routes/api.php; then
  echo "lewati (sudah ada): route Fase 2 di routes/api.php"
else
  cp routes/api.php routes/api.php.sebelum-fase2
  python3 - <<'PY'
import re, sys
p = 'routes/api.php'
s = open(p, encoding='utf-8').read()

uses = (
    "use App\\Http\\Controllers\\Api\\PembelianController;\n"
    "use App\\Http\\Controllers\\Api\\PenerimaanController;\n"
    "use App\\Http\\Controllers\\Api\\ReturSupplierController;\n"
)
anchor_use = "use App\\Http\\Controllers\\Api\\MasterController;\n"
if anchor_use not in s:
    sys.exit("Gagal: baris 'use ...MasterController;' tidak ditemukan di routes/api.php")
s = s.replace(anchor_use, anchor_use + uses, 1)

blok = """    // Fase 2: pembelian, penerimaan, retur ke supplier. Memakai scope yang sudah ada (tanpa perubahan Keycloak).
    Route::middleware('jwt:atk:laporan')->group(function () {
        Route::get('/pembelian', [PembelianController::class, 'index']);
        Route::get('/pembelian/{pesanan:nomor}', [PembelianController::class, 'show']);
        Route::get('/penerimaan', [PenerimaanController::class, 'index']);
        Route::get('/penerimaan/{penerimaan:nomor}', [PenerimaanController::class, 'show']);
        Route::get('/retur', [ReturSupplierController::class, 'index']);
        Route::get('/retur/{retur:nomor}', [ReturSupplierController::class, 'show']);
    });

    Route::middleware('jwt:atk:kelola')->group(function () {
        Route::post('/pembelian', [PembelianController::class, 'store']);
        Route::post('/pembelian/{pesanan:nomor}/pemesanan', [PembelianController::class, 'pesan']);
        Route::post('/pembelian/{pesanan:nomor}/pembatalan', [PembelianController::class, 'batalkan']);
        Route::post('/pembelian/{pesanan:nomor}/penerimaan', [PenerimaanController::class, 'store']);
        Route::post('/pembelian/{pesanan:nomor}/retur', [ReturSupplierController::class, 'store']);
    });

"""
anchor = "    Route::middleware('jwt:atk:audit')->group(function () {\n"
if anchor not in s:
    sys.exit("Gagal: grup route 'jwt:atk:audit' tidak ditemukan di routes/api.php")
s = s.replace(anchor, blok + anchor, 1)
open(p, 'w', encoding='utf-8').write(s)
print("ubah              : routes/api.php (cadangan: routes/api.php.sebelum-fase2)")
PY
fi

cat <<'SELESAI'

Selesai. Langkah berikutnya:

  ./vendor/bin/sail artisan migrate
  ./vendor/bin/sail artisan route:list --path=api | grep -E "pembelian|penerimaan|retur"
  ./vendor/bin/sail artisan test

Fragmen OpenAPI ada di docs/openapi-fase2.yaml (gabungkan ke openapi.yaml).
SELESAI
