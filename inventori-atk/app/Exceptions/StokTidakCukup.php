<?php

namespace App\Exceptions;

use RuntimeException;

class StokTidakCukup extends RuntimeException
{
    public function __construct(
        public readonly string $kode,
        public readonly int $tersedia,
        public readonly int $diminta,
        ?string $detail = null,
    ) {
        parent::__construct($detail ?? "Stok {$kode} tinggal {$tersedia}, tidak bisa dikurangi {$diminta}.");
    }
}
