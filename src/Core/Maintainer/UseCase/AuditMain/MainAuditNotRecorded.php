<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use RuntimeException;

final class MainAuditNotRecorded extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self(sprintf('The ledger did not record the audit of main: %s', $reason));
    }

    public static function forTheBlocker(int $issue, string $reason): self
    {
        return new self(sprintf('The ledger did not record blocker issue #%d for the audit of main: %s', $issue, $reason));
    }
}
