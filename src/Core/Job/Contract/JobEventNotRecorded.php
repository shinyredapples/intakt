<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class JobEventNotRecorded extends RuntimeException implements ReportableFailure
{
    private function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }

    public static function for(string $kind, string $reason): self
    {
        return new self($kind, sprintf('The ledger did not record the job event "%s": %s', $kind, $reason));
    }

    // The runner writes these kinds only once the container is gone, so a caller can still count the job that ran.
    public function afterTheJobEnded(): bool
    {
        return in_array($this->kind, [LedgerEventKind::JobEnded->value, LedgerEventKind::JobStartCheckFailed->value, LedgerEventKind::JobEgressRefused->value], true);
    }
}
