<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Psr\Log\AbstractLogger;
use Stringable;

// Runs its closure once, before the statement that follows the lock of a change's findings, because DBAL logs a statement before it runs, and only after the lock has the transaction taken SQLite's write lock.
final class AfterTheChangeIsLocked extends AbstractLogger
{
    private const string LOCK = 'UPDATE change_findings SET rounds = rounds WHERE project';

    private bool $locked = false;
    private bool $ran = false;

    /**
     * @param Closure(): void $meanwhile
     */
    public function __construct(private readonly Closure $meanwhile)
    {
    }

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $sql = $context['sql'] ?? null;

        if (!is_string($sql) || $this->ran) {
            return;
        }

        if (!$this->locked) {
            $this->locked = str_starts_with($sql, self::LOCK);

            return;
        }

        $this->ran = true;
        ($this->meanwhile)();
    }
}
