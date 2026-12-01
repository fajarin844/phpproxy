<?php

declare(strict_types=1);

/**
 * Pelanggaran protokol / timeout yang aman dipetakan ke status HTTP.
 */
final class ProtocolException extends RuntimeException
{
    public function __construct(string $message, private int $statusCode = 400)
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
