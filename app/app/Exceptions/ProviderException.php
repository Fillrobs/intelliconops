<?php

namespace App\Exceptions;

use RuntimeException;

class ProviderException extends RuntimeException
{
    public function __construct(public readonly array $diagnostics)
    {
        parent::__construct((string) ($diagnostics['message'] ?? 'Cloud provider operation failed.'));
    }
}
