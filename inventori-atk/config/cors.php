<?php

/**
 * CORS: UI berjalan di alamat berbeda (mis. http://localhost:3000) dari API,
 * jadi API harus mengizinkan origin UI dan membuka header yang perlu dibaca UI.
 */
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_filter(array_map('trim', explode(',', env('UI_ORIGIN', 'http://localhost:3000')))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['Location', 'Retry-After', 'WWW-Authenticate'],
    'max_age' => 600,
    'supports_credentials' => false,
];
