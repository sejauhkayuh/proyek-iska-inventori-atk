<?php

/**
 * Pengaturan resource server (OAuth 2.0 / OpenID Connect) untuk Layanan Inventori ATK.
 * Nilai diambil dari .env; jangan menulis rahasia langsung di berkas ini.
 */
return [
    // Alamat Keycloak sebagaimana dilihat klien (browser). Harus sama dengan claim "iss" pada token.
    'issuer' => env('OIDC_ISSUER', 'http://localhost:8080/realms/atk'),

    // Alamat kunci publik (JWKS). Diambil oleh container aplikasi lewat nama layanan "keycloak".
    'jwks_url' => env('OIDC_JWKS_URL', 'http://keycloak:8080/realms/atk/protocol/openid-connect/certs'),

    // Token hanya diterima bila claim "aud" memuat nilai ini.
    'audience' => env('OIDC_AUDIENCE', 'atk-api'),

    // Toleransi selisih jam (detik) saat memeriksa exp, nbf, dan iat.
    'leeway' => 30,

    // Peran (realm role) yang bermakna bagi sistem. Peran bawaan Keycloak tidak ditampilkan.
    'peran' => ['super_admin', 'admin_purchasing', 'kepala_purchasing', 'petugas_gudang', 'karyawan', 'auditor', 'petugas'],

    // Rate limiting per pengguna (claim sub), atau per klien (azp) untuk service account.
    'batas_per_menit' => (int) env('OIDC_BATAS_PER_MENIT', 120),
];
