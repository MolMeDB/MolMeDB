<?php

namespace App\Services\External\Chemical\Unichem;

use App\Services\External\ExternalServiceUnavailableException;
use Throwable;

/**
 * UniChem gave no usable answer (no connection, a server error or rate
 * limiting), which says nothing about whether the identifier exists.
 */
class UnichemUnavailableException extends ExternalServiceUnavailableException
{
    public function __construct(string $message = '', ?Throwable $previous = null)
    {
        parent::__construct('UniChem', $message, $previous);
    }
}
