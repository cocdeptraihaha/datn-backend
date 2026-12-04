<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A checkout rule failed. The reason drives the HTTP shape returned by the
 * checkout controllers, so legacy consumers keep their exact error bodies.
 */
class CheckoutException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly array $context = [],
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
