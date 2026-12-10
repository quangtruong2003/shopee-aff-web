<?php

namespace App\Exceptions;

use RuntimeException;

class ShopeeLinkException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'INVALID_LINK',
    ) {
        parent::__construct($message);
    }
}
