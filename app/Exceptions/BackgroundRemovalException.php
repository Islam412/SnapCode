<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class BackgroundRemovalException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $model = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
