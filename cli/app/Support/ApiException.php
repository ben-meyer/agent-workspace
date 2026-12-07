<?php

namespace App\Support;

use RuntimeException;

class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $exitCode = 1,
        public readonly string $errorCode = 'error',
        public readonly int $status = 0,
        public readonly array $body = [],
    ) {
        parent::__construct($message);
    }

    public static function fromStatus(int $status, array $body): self
    {
        $code = (string) ($body['error'] ?? 'error');
        $message = (string) ($body['message'] ?? 'Request failed with HTTP '.$status);
        $exit = match (true) {
            $status === 401 => 2,
            $status === 403 => 3,
            $status === 404 => 4,
            $status === 429, $status === 409 => 5,
            default => 1,
        };

        return new self($message, $exit, $code, $status, $body);
    }
}
