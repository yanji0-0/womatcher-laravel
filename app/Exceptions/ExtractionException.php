<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class ExtractionException extends RuntimeException implements ShouldntReport
{
    public function __construct(
        string $message,
        public readonly int $status = 422,
        public readonly ?array $diagnostics = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
