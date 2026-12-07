<?php

namespace App\Exceptions;

use RuntimeException;

/** Barang belum boleh diserahkan karena permintaan belum disetujui. */
class PermintaanBelumDisetujui extends RuntimeException
{
    public function __construct(public readonly string $nomor)
    {
        parent::__construct("Permintaan {$nomor} belum disetujui, barang belum dapat diserahkan.");
    }
}
