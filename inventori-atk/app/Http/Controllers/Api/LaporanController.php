<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BarangTidakDitemukan;
use App\Http\Controllers\Controller;
use App\Models\Barang;
use App\Models\RiwayatStok;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Laporan persediaan. Semua laporan dapat diunduh sebagai CSV dengan ?format=csv.
 * Saldo awal dan akhir dihitung dari stok sekarang dikurangi perubahan sesudahnya, sehingga tetap benar
 * walau ada stok awal yang tidak punya baris riwayat.
 */
class LaporanController extends Controller
{
    private function rentang(Request $request): array
    {
        $request->validate([
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return [
            $request->filled('dari') ? $request->query('dari').' 00:00:00' : null,
            $request->filled('sampai') ? $request->query('sampai').' 23:59:59' : null,
        ];
    }

    private function keluarkan(Request $request, string $nama, array $kolom, array $baris, array $meta = [])
    {
        if ($request->query('format') === 'csv') {
            return Csv::respons($nama.'-'.now()->format('Ymd').'.csv', $kolom, $baris);
        }

        return response()->json(['data' => $baris, 'meta' => $meta]);
    }

    /** Stok saat ini seluruh barang aktif. */
    public function stok(Request $request)
    {
        $request->validate([
            'kategori_id' => ['nullable', 'integer'],
            'lokasi_id' => ['nullable', 'integer'],
            'hanya_menipis' => ['nullable', 'boolean'],
        ]);

        $query = DB::table('barang')
            ->leftJoin('kategori', 'kategori.id', '=', 'barang.kategori_id')
            ->leftJoin('lokasi', 'lokasi.id', '=', 'barang.lokasi_id')
            ->where('barang.aktif', true)
            ->select('barang.kode', 'barang.nama', 'barang.satuan', 'barang.stok', 'barang.stok_minimum', 'kategori.nama as kategori', 'lokasi.nama as lokasi')
            ->orderBy('barang.kode');

        if ($request->filled('kategori_id')) {
            $query->where('barang.kategori_id', (int) $request->query('kategori_id'));
        }
        if ($request->filled('lokasi_id')) {
            $query->where('barang.lokasi_id', (int) $request->query('lokasi_id'));
        }
        if ($request->boolean('hanya_menipis')) {
            $query->whereColumn('barang.stok', '<=', 'barang.stok_minimum');
        }

        $baris = $query->get()->map(function ($b) {
            $stok = (int) $b->stok;
            $min = (int) $b->stok_minimum;

            return [
                'kode' => $b->kode, 'nama' => $b->nama, 'kategori' => $b->kategori, 'lokasi' => $b->lokasi,
                'satuan' => $b->satuan, 'stok' => $stok, 'stok_minimum' => $min,
                'status' => $stok <= 0 ? 'habis' : ($stok <= $min ? 'menipis' : 'aman'),
            ];
        })->values()->all();

        return $this->keluarkan($request, 'laporan-stok', [
            'kode' => 'Kode', 'nama' => 'Nama', 'kategori' => 'Kategori', 'lokasi' => 'Lokasi', 'satuan' => 'Satuan',
            'stok' => 'Stok', 'stok_minimum' => 'Stok minimum', 'status' => 'Status',
        ], $baris, ['dibuat_pada' => now()->toIso8601String()]);
    }

    /** Kartu stok satu barang: saldo awal, setiap mutasi dengan saldo berjalan, dan saldo akhir. */
    public function kartuStok(Request $request)
    {
        $request->validate(['kode_barang' => ['required', 'string', 'regex:/^[A-Z]{3}-[0-9]{3}$/']]);
        [$dari, $sampai] = $this->rentang($request);

        $barang = Barang::where('kode', $request->query('kode_barang'))->first();
        if (! $barang) {
            throw new BarangTidakDitemukan((string) $request->query('kode_barang'));
        }

        $stokAwal = (int) $barang->stok - (int) RiwayatStok::where('barang_id', $barang->id)
            ->when($dari, fn ($q) => $q->where('created_at', '>=', $dari))->sum('perubahan');

        $rows = RiwayatStok::where('barang_id', $barang->id)
            ->when($dari, fn ($q) => $q->where('created_at', '>=', $dari))
            ->when($sampai, fn ($q) => $q->where('created_at', '<=', $sampai))
            ->orderBy('id')->get();

        $saldo = $stokAwal;
        $baris = [];
        foreach ($rows as $r) {
            $p = (int) $r->perubahan;
            $saldo += $p;
            $baris[] = [
                'waktu' => Carbon::parse($r->created_at)->toIso8601String(),
                'alasan' => $r->alasan,
                'masuk' => max(0, $p),
                'keluar' => max(0, -$p),
                'saldo' => $saldo,
                'oleh' => $r->oleh,
                'permintaan_nomor' => $r->permintaan_nomor,
            ];
        }

        return $this->keluarkan($request, 'kartu-stok-'.$barang->kode, [
            'waktu' => 'Waktu', 'alasan' => 'Alasan', 'masuk' => 'Masuk', 'keluar' => 'Keluar', 'saldo' => 'Saldo',
            'oleh' => 'Oleh', 'permintaan_nomor' => 'No. permintaan',
        ], $baris, [
            'barang' => ['kode' => $barang->kode, 'nama' => $barang->nama, 'satuan' => $barang->satuan],
            'stok_awal' => $stokAwal, 'stok_akhir' => $saldo,
        ]);
    }

    /** Mutasi seluruh barang pada rentang tanggal: stok awal, masuk, keluar, stok akhir. */
    public function mutasi(Request $request)
    {
        [$dari, $sampai] = $this->rentang($request);

        $totalSetelah = function (?string $batas, string $op) {
            return RiwayatStok::selectRaw('barang_id, SUM(perubahan) as total')
                ->when($batas, fn ($q) => $q->where('created_at', $op, $batas))
                ->groupBy('barang_id')->pluck('total', 'barang_id');
        };

        $setelahDari = $totalSetelah($dari, '>=');
        $setelahSampai = $sampai ? $totalSetelah($sampai, '>') : collect();

        $rentang = RiwayatStok::selectRaw('barang_id, SUM(CASE WHEN perubahan > 0 THEN perubahan ELSE 0 END) as masuk, SUM(CASE WHEN perubahan < 0 THEN -perubahan ELSE 0 END) as keluar')
            ->when($dari, fn ($q) => $q->where('created_at', '>=', $dari))
            ->when($sampai, fn ($q) => $q->where('created_at', '<=', $sampai))
            ->groupBy('barang_id')->get()->keyBy('barang_id');

        $baris = Barang::where('aktif', true)->orderBy('kode')->get()->map(function ($b) use ($setelahDari, $setelahSampai, $rentang) {
            $stok = (int) $b->stok;

            return [
                'kode' => $b->kode, 'nama' => $b->nama, 'satuan' => $b->satuan,
                'stok_awal' => $stok - (int) ($setelahDari[$b->id] ?? 0),
                'masuk' => (int) ($rentang[$b->id]->masuk ?? 0),
                'keluar' => (int) ($rentang[$b->id]->keluar ?? 0),
                'stok_akhir' => $stok - (int) ($setelahSampai[$b->id] ?? 0),
            ];
        })->values()->all();

        return $this->keluarkan($request, 'laporan-mutasi', [
            'kode' => 'Kode', 'nama' => 'Nama', 'satuan' => 'Satuan', 'stok_awal' => 'Stok awal',
            'masuk' => 'Masuk', 'keluar' => 'Keluar', 'stok_akhir' => 'Stok akhir',
        ], $baris, ['dari' => $request->query('dari'), 'sampai' => $request->query('sampai')]);
    }

    /** Pemakaian barang per departemen (hanya permintaan yang sudah diserahkan). */
    public function pemakaianDepartemen(Request $request)
    {
        $request->validate([
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $query = DB::table('permintaan_item as i')
            ->join('permintaan as p', 'p.id', '=', 'i.permintaan_id')
            ->join('barang as b', 'b.kode', '=', 'i.kode_barang')
            ->leftJoin('departemen as d', 'd.id', '=', 'p.departemen_id')
            ->where('p.status', 'diserahkan')
            ->selectRaw('COALESCE(d.nama, p.bagian) as departemen, b.kode as kode_barang, b.nama as nama_barang, b.satuan as satuan, SUM(i.jumlah) as total')
            ->groupByRaw('COALESCE(d.nama, p.bagian), b.kode, b.nama, b.satuan')
            ->orderByRaw('COALESCE(d.nama, p.bagian)')
            ->orderBy('b.kode');

        if ($request->filled('dari')) {
            $query->whereDate('p.diserahkan_pada', '>=', $request->query('dari'));
        }
        if ($request->filled('sampai')) {
            $query->whereDate('p.diserahkan_pada', '<=', $request->query('sampai'));
        }

        $baris = $query->get()->map(fn ($r) => [
            'departemen' => $r->departemen, 'kode_barang' => $r->kode_barang, 'nama_barang' => $r->nama_barang,
            'satuan' => $r->satuan, 'total' => (int) $r->total,
        ])->values()->all();

        return $this->keluarkan($request, 'pemakaian-per-departemen', [
            'departemen' => 'Departemen', 'kode_barang' => 'Kode', 'nama_barang' => 'Barang', 'satuan' => 'Satuan', 'total' => 'Total diserahkan',
        ], $baris, ['dari' => $request->query('dari'), 'sampai' => $request->query('sampai')]);
    }
}
