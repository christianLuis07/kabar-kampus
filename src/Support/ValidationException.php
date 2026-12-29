<?php

declare(strict_types=1);

namespace KabarKampus\Support;

/** Thrown for user-correctable input errors; messages are safe to show. */
final class ValidationException extends \RuntimeException
{
    /** @param array<string,string> $errors */
    public function __construct(private readonly array $errors, string $message = 'Data yang dikirim belum valid.')
    {
        parent::__construct($message);
    }

    /** @return array<string,string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
