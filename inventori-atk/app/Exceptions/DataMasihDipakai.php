<?php

namespace App\Exceptions;

use RuntimeException;

/** Data master tidak boleh dihapus karena masih dipakai data lain. */
class DataMasihDipakai extends RuntimeException
{
}
