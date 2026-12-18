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
