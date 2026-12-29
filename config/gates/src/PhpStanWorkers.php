<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class PhpStanWorkers
{
    public const string VARIABLE = 'INTAKT_PHPSTAN_WORKERS';

    // Because a ceiling above any real processor count asks for nothing more than automatic does, and a longer number could overflow an integer.
    public const int MOST = 9999;

    public static function fromEnvironment(): ?int
    {
        $value = getenv(self::VARIABLE);

        if (false === $value) {
            return null;
        }

        if (1 !== preg_match('/\A[1-9]\d{0,3}\z/', $value)) {
            throw new ScopeFailure(self::VARIABLE.' names no number of PHPStan analysis workers: expected a positive whole number from 1 to '.self::MOST);
        }

        return (int) $value;
    }
}
