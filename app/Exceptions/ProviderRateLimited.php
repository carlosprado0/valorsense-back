<?php

namespace App\Exceptions;

use RuntimeException;

class ProviderRateLimited extends RuntimeException
{
    public function __construct(public readonly int $delay, string $provider = 'HenrikDev')
    {
        parent::__construct('A solicitação foi adiada pelo limite do provedor '.$provider.'.');
    }
}
