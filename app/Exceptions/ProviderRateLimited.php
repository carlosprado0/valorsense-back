<?php

namespace App\Exceptions;

use RuntimeException;

class ProviderRateLimited extends RuntimeException
{
    public function __construct(public readonly int $delay)
    {
        parent::__construct('A coleta foi adiada pelo limite da HenrikDev.');
    }
}
