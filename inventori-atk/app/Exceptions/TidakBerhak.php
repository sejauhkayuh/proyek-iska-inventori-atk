<?php

namespace App\Exceptions;

use RuntimeException;

/** Pemanggil punya scope yang cukup, tetapi data yang diminta bukan miliknya. */
class TidakBerhak extends RuntimeException
{
}
