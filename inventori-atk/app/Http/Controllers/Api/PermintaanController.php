<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\TidakBerhak;
use App\Http\Controllers\Controller;
use App\Http\Resources\PermintaanResource;
use App\Models\Permintaan;
use App\Services\PermintaanService;
use App\Support\Pelaku;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PermintaanController extends Controller
{
    private const RELASI = ['items.barang', 'departemen'];

    public function __construct(private readonly PermintaanService $layanan)
    {
    }

    /**
     * Daftar permintaan, terbaru lebih dulu (maksimal 200). Petugas gudang, pejabat penyetuju, dan pengguna
     * laporan melihat semuanya; karyawan hanya melihat permintaan miliknya sendiri.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['nullable', 'in:diajukan,disetujui,diserahkan,ditolak,dibatalkan'],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d'],
            'kode_barang' => ['nullable', 'string', 'max:7'],
            'departemen_id' => ['nullable', 'integer'],
            'saya' => ['nullable', 'boolean'],
        ]);

        $pelaku = Pelaku::dari($request);
        $query = Permintaan::with(self::RELASI)->orderByDesc('id')->limit(200);

        if (! $pelaku['lihat_semua'] || $request->boolean('saya')) {
            $query->where('pemohon_username', $pelaku['username'] ?? '__tidak-ada__');
        }
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('dari')) {
            $query->whereDate('created_at', '>=', $request->query('dari'));
        }
        if ($request->filled('sampai')) {
            $query->whereDate('created_at', '<=', $request->query('sampai'));
        }
        if ($request->filled('departemen_id')) {
            $query->where('departemen_id', (int) $request->query('departemen_id'));
        }
        if ($request->filled('kode_barang')) {
            $kode = $request->query('kode_barang');
            $query->whereHas('items', fn ($i) => $i->where('kode_barang', $kode));
        }

        return PermintaanResource::collection($query->get());
    }

    /**
     * Mengajukan permintaan. Dapat memuat banyak barang ("items"), atau satu barang dengan field lama
     * kode_barang dan jumlah. Pemohon diambil dari token pengguna yang login.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'departemen_id' => ['nullable', 'integer', 'exists:departemen,id'],
            'bagian' => ['nullable', 'required_without:departemen_id', 'string', 'max:80'],
            'pemohon' => ['nullable', 'string', 'max:120'],
            'catatan' => ['nullable', 'string', 'max:500'],
            'items' => ['required_without:kode_barang', 'array', 'min:1', 'max:30'],
            'items.*.kode_barang' => ['required', 'string', 'regex:/^[A-Z]{3}-[0-9]{3}$/', 'distinct'],
            'items.*.jumlah' => ['required', 'integer', 'min:1', 'max:100000'],
            'kode_barang' => ['required_without:items', 'string', 'regex:/^[A-Z]{3}-[0-9]{3}$/'],
            'jumlah' => ['required_with:kode_barang', 'integer', 'min:1', 'max:100000'],
        ]);

        $items = $data['items'] ?? [['kode_barang' => $data['kode_barang'], 'jumlah' => (int) $data['jumlah']]];
        $items = array_map(fn ($i) => ['kode_barang' => $i['kode_barang'], 'jumlah' => (int) $i['jumlah']], $items);

        $p = $this->layanan->ajukan(
            $items,
            isset($data['departemen_id']) ? (int) $data['departemen_id'] : null,
            $data['bagian'] ?? null,
            $data['pemohon'] ?? null,
            $data['catatan'] ?? null,
            Pelaku::dari($request),
        );

        return (new PermintaanResource($p->load(self::RELASI)))
            ->response()
            ->setStatusCode(201)
            ->header('Location', url('/api/v1/permintaan/'.$p->nomor));
    }

    public function show(Request $request, Permintaan $permintaan): PermintaanResource
    {
        $pelaku = Pelaku::dari($request);

        if (! $pelaku['lihat_semua'] && $permintaan->pemohon_username !== $pelaku['username']) {
            throw new TidakBerhak('Permintaan ini bukan milik Anda.');
        }

        return new PermintaanResource($permintaan->load(self::RELASI));
    }

    public function setujui(Request $request, Permintaan $permintaan): PermintaanResource
    {
        $request->validate(['catatan' => ['nullable', 'string', 'max:255']]);
        $p = $this->layanan->setujui($permintaan, Pelaku::dari($request), $request->input('catatan'));

        return new PermintaanResource($p->load(self::RELASI));
    }

    public function tolak(Request $request, Permintaan $permintaan): PermintaanResource
    {
        $data = $request->validate(['alasan' => ['required', 'string', 'max:255']]);
        $p = $this->layanan->tolak($permintaan, Pelaku::dari($request), $data['alasan']);

        return new PermintaanResource($p->load(self::RELASI));
    }

    public function serahkan(Request $request, Permintaan $permintaan): PermintaanResource
    {
        $p = $this->layanan->serahkan($permintaan, Pelaku::dari($request));

        return new PermintaanResource($p->load(self::RELASI));
    }

    public function batalkan(Request $request, Permintaan $permintaan): PermintaanResource
    {
        $p = $this->layanan->batalkan($permintaan, Pelaku::dari($request));

        return new PermintaanResource($p->load(self::RELASI));
    }
}
