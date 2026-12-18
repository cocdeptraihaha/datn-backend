<?php

namespace App\Services\Invoices;

use RuntimeException;

class InvoiceOperationException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $status = 409,
    ) {
        parent::__construct($message);
    }
}
