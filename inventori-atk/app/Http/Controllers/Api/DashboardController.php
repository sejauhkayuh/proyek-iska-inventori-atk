<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Barang;
use App\Models\Permintaan;
use App\Models\RiwayatStok;
use Illuminate\Http\JsonResponse;

/** Ringkasan untuk halaman utama petugas, purchasing, penyetuju, dan auditor. */
class DashboardController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $awalBulan = now()->startOfMonth();
        $menipis = fn () => Barang::where('aktif', true)->whereColumn('stok', '<=', 'stok_minimum');

        $ringkasan = [
            'jumlah_barang' => Barang::where('aktif', true)->count(),
            'barang_menipis' => $menipis()->count(),
            'permintaan_diajukan' => Permintaan::where('status', 'diajukan')->count(),
            'permintaan_siap_diserahkan' => Permintaan::where('status', 'disetujui')->count(),
            'permintaan_diserahkan_bulan_ini' => Permintaan::where('status', 'diserahkan')->where('diserahkan_pada', '>=', $awalBulan)->count(),
            'barang_masuk_bulan_ini' => (int) RiwayatStok::where('perubahan', '>', 0)->where('created_at', '>=', $awalBulan)->sum('perubahan'),
            'barang_keluar_bulan_ini' => abs((int) RiwayatStok::where('perubahan', '<', 0)->where('created_at', '>=', $awalBulan)->sum('perubahan')),
        ];

        $barangMenipis = $menipis()->with('lokasi')->orderBy('stok')->orderBy('kode')->limit(10)->get()
            ->map(fn ($b) => [
                'kode' => $b->kode, 'nama' => $b->nama, 'satuan' => $b->satuan,
                'stok' => (int) $b->stok, 'stok_minimum' => (int) $b->stok_minimum, 'lokasi' => $b->lokasi?->nama,
            ])->values()->all();

        $terbaru = Permintaan::with('departemen')->orderByDesc('id')->limit(5)->get()
            ->map(fn ($p) => [
                'nomor' => $p->nomor, 'pemohon' => $p->pemohon, 'bagian' => $p->bagian,
                'status' => $p->status, 'dibuat_pada' => $p->created_at?->toIso8601String(),
            ])->values()->all();

        return response()->json(['data' => [
            'ringkasan' => $ringkasan,
            'barang_menipis' => $barangMenipis,
            'permintaan_terbaru' => $terbaru,
        ]]);
    }
}
