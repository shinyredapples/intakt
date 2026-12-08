<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use InvalidArgumentException;

// The owner types these values, so each refusal says which one to fix and nothing is stored.
final class CeilingOverrideRefused extends InvalidArgumentException implements ReportableFailure
{
    public static function accountKey(string $key): self
    {
        return new self(sprintf('"%s" is not an account key: write the provider and the account name joined by a dot, such as claude_code.main.', $key));
    }

    public static function accountLength(string $name, int $length): self
    {
        return new self(sprintf('The account name is %d characters long: write one of at most %d characters.', strlen($name), $length));
    }

    public static function window(string $window): self
    {
        $names = implode(' or ', array_map(static fn (UsageWindow $case): string => $case->value, UsageWindow::cases()));

        return new self(sprintf('"%s" is not a usage window: write %s.', $window, $names));
    }

    public static function ceiling(string $ceiling): self
    {
        return new self(sprintf('"%s" is not a ceiling: write a percent from 1 to 100.', $ceiling));
    }

    public static function expiry(string $expiry): self
    {
        return new self(sprintf('"%s" is not a time in the future: write a UTC moment such as 2026-12-10T08:00:00Z.', $expiry));
    }
}
