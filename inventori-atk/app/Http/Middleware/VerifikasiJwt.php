<?php

namespace App\Http\Middleware;

use App\Support\Problem;
use Closure;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Resource server: menerima permintaan hanya bila membawa access token (JWT) yang
 * ditandatangani Keycloak, ditujukan untuk layanan ini, dan memiliki scope yang diminta.
 *
 * Pemakaian di route: ->middleware('jwt:atk:kelola'), atau ->middleware('jwt') bila
 * cukup membutuhkan token yang sah tanpa scope tertentu.
 *
 * Urutan pemeriksaan: token ada -> tanda tangan, masa berlaku, issuer, audience (401)
 * -> rate limiting per pengguna (429) -> scope (403).
 */
class VerifikasiJwt
{
    public function handle(Request $request, Closure $next, ?string $scopeWajib = null): Response
    {
        $token = $request->bearerToken();
        if (! $token) {
            return $this->tolak($request, 401, 'token-tidak-ada', 'Token tidak ada',
                'Sertakan header Authorization: Bearer <access token>.', 'Bearer realm="atk-api"');
        }

        try {
            JWT::$leeway = config('oidc.leeway');
            // Memeriksa tanda tangan (kunci publik dari JWKS), exp, nbf, dan iat.
            $klaim = JWT::decode($token, JWK::parseKeySet($this->jwks()));
        } catch (Throwable $e) {
            return $this->tolak($request, 401, 'token-tidak-valid', 'Token tidak valid', $e->getMessage(),
                'Bearer error="invalid_token"');
        }

        // php-jwt tidak memeriksa issuer dan audience; layanan wajib memeriksanya sendiri.
        if (($klaim->iss ?? null) !== config('oidc.issuer')
            || ! in_array(config('oidc.audience'), (array) ($klaim->aud ?? []), true)) {
            return $this->tolak($request, 401, 'token-tidak-valid', 'Token tidak valid',
                'Token tidak diterbitkan oleh penerbit yang dipercaya atau tidak ditujukan untuk layanan ini.',
                'Bearer error="invalid_token"');
        }

        // Rate limiting per pengguna (sub); service account memakai klien (azp).
        $kunci = 'atk-api:'.($klaim->sub ?? $klaim->azp ?? 'anon');
        $batas = (int) config('oidc.batas_per_menit');
        if (RateLimiter::tooManyAttempts($kunci, $batas)) {
            $detik = RateLimiter::availableIn($kunci);

            return Problem::response(429, 'terlalu-banyak-permintaan', 'Terlalu banyak permintaan',
                "Batas {$batas} permintaan per menit terlampaui. Coba lagi dalam {$detik} detik.",
                '/'.$request->path())->header('Retry-After', (string) $detik);
        }
        RateLimiter::hit($kunci, 60);

        // Autentikasi selesai; sekarang otorisasi. Peran tidak diperiksa di sini: Keycloak sudah
        // menerjemahkan peran menjadi scope saat token diterbitkan, jadi layanan cukup memeriksa scope.
        $scope = array_values(array_filter(explode(' ', $klaim->scope ?? '')));
        if ($scopeWajib !== null && ! in_array($scopeWajib, $scope, true)) {
            return $this->tolak($request, 403, 'scope-tidak-cukup', 'Izin tidak cukup',
                "Operasi ini membutuhkan scope {$scopeWajib}.",
                "Bearer error=\"insufficient_scope\", scope=\"{$scopeWajib}\"");
        }

        // azp = aplikasi yang meminta token.
        $request->attributes->set('klien', $klaim->azp ?? null);

        // Token pengguna yang login membawa preferred_username; token service account tidak.
        $request->attributes->set('pengguna', isset($klaim->preferred_username) ? [
            'sub' => $klaim->sub ?? null,
            'username' => $klaim->preferred_username,
            'nama' => $klaim->name ?? null,
            'peran' => array_values(array_intersect(config('oidc.peran'), $klaim->realm_access->roles ?? [])),
        ] : null);
        $request->attributes->set('scope', $scope);

        return $next($request);
    }

    private function jwks(): array
    {
        // JWKS disimpan 10 menit. Bila Keycloak merotasi kunci, token dengan kunci baru
        // ditolak sampai cache kedaluwarsa.
        $jwks = Cache::remember('oidc.jwks', 600,
            fn () => Http::timeout(5)->get(config('oidc.jwks_url'))->throw()->json());

        // Keycloak juga menerbitkan kunci enkripsi (use=enc); yang dipakai hanya kunci tanda tangan.
        $jwks['keys'] = array_values(array_filter($jwks['keys'], fn ($k) => ($k['use'] ?? 'sig') === 'sig'));

        return $jwks;
    }

    private function tolak(Request $request, int $status, string $slug, string $judul, string $detail,
        string $tantangan): Response
    {
        return Problem::response($status, $slug, $judul, $detail, '/'.$request->path())
            ->header('WWW-Authenticate', $tantangan);
    }
}
