<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

use RuntimeException;

final class RemainderRefused extends RuntimeException
{
    public static function notJson(): self
    {
        return new self('the remainder is not a JSON object');
    }

    public static function emptyField(string $field): self
    {
        return new self(sprintf('the remainder\'s %s is not a non-empty text', $field));
    }

    public static function titleNotOneLine(): self
    {
        return new self('the remainder\'s title spans more than one line');
    }

    public static function tooLong(string $what, int $limit): self
    {
        return new self(sprintf('the remainder\'s %s is longer than %d bytes', $what, $limit));
    }
}
