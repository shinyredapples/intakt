<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Psr\Log\AbstractLogger;
use Stringable;

// Runs another connection's write once, when DBAL's logging middleware reports the second ledger read, so a test can force a commit between two reads.
final class BeforeTheSecondLedgerRead extends AbstractLogger
{
    private int $reads = 0;

    public function __construct(
        private readonly Closure $write,
    ) {
    }

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $sql = $context['sql'] ?? null;

        if (is_string($sql) && str_starts_with($sql, 'SELECT') && str_contains($sql, 'ledger_event') && 2 === ++$this->reads) {
            ($this->write)();
        }
    }
}
