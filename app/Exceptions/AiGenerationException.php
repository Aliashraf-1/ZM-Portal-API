<?php

namespace App\Exceptions;

use RuntimeException;

/** An expected, safe-to-display failure before any generated test is saved. */
class AiGenerationException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 502,
        public readonly string $errorCode = 'ai_generation_failed',
    ) {
        parent::__construct($message);
    }
}
