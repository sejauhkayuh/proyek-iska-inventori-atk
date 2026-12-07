<?php

use App\Exceptions\BarangTidakDitemukan;
use App\Exceptions\DataMasihDipakai;
use App\Exceptions\PermintaanBelumDisetujui;
use App\Exceptions\PermintaanSudahDiproses;
use App\Exceptions\StokTidakCukup;
use App\Exceptions\TidakBerhak;
use App\Http\Middleware\VerifikasiJwt;
use App\Support\Problem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['jwt' => VerifikasiJwt::class]);

        // Autentikasi harus berjalan sebelum route model binding. Tanpa ini, kode barang yang
        // tidak ada dijawab 404 walaupun permintaan tidak membawa token.
        $middleware->prependToPriorityList(SubstituteBindings::class, VerifikasiJwt::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([
            StokTidakCukup::class,
            PermintaanSudahDiproses::class,
            BarangTidakDitemukan::class,
            TidakBerhak::class,
            DataMasihDipakai::class,
            PermintaanBelumDisetujui::class,
        ]);

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return Problem::response(
                    422,
                    'validasi-gagal',
                    'Isi permintaan tidak valid',
                    'Satu atau lebih field tidak memenuhi kontrak.',
                    '/'.$request->path(),
                    ['errors' => $e->errors()],
                );
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return Problem::response(
                    404,
                    'tidak-ditemukan',
                    'Sumber daya tidak ditemukan',
                    'Tidak ada sumber daya pada alamat ini.',
                    '/'.$request->path(),
                );
            }
        });

        $exceptions->render(function (BarangTidakDitemukan $e, Request $request) {
            return Problem::response(
                404,
                'barang-tidak-ditemukan',
                'Barang tidak ditemukan',
                $e->getMessage(),
                '/'.$request->path(),
            );
        });

        $exceptions->render(function (TidakBerhak $e, Request $request) {
            return Problem::response(
                403,
                'tidak-berhak',
                'Akses ditolak',
                $e->getMessage(),
                '/'.$request->path(),
            );
        });

        $exceptions->render(function (StokTidakCukup $e, Request $request) {
            return Problem::response(
                409,
                'stok-tidak-cukup',
                'Stok tidak cukup',
                $e->getMessage(),
                '/'.$request->path(),
                ['stok_tersedia' => $e->tersedia],
            );
        });

        $exceptions->render(function (PermintaanSudahDiproses $e, Request $request) {
            return Problem::response(
                409,
                'permintaan-sudah-diproses',
                'Permintaan sudah diproses',
                $e->getMessage(),
                '/'.$request->path(),
            );
        });

        $exceptions->render(function (PermintaanBelumDisetujui $e, Request $request) {
            return Problem::response(
                409,
                'permintaan-belum-disetujui',
                'Permintaan belum disetujui',
                $e->getMessage(),
                '/'.$request->path(),
            );
        });

        $exceptions->render(function (DataMasihDipakai $e, Request $request) {
            return Problem::response(
                409,
                'data-masih-dipakai',
                'Data masih dipakai',
                $e->getMessage(),
                '/'.$request->path(),
            );
        });
    })->create();
