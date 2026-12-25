<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;
use LogicException;

final readonly class BootRetry
{
    private function __construct(
        public BootRetryState $state,
        // All retries this head was ever promised, because a head whose retry led to a round must not start over with a full budget.
        public int $promised = 0,
        // Only an owed or exhausted retry has one, because only those answer with an earlier failure.
        private ?FailedBoot $failure = null,
        private ?DateTimeImmutable $dueAt = null,
    ) {
    }

    public static function available(int $promised = 0): self
    {
        return new self(BootRetryState::Available, $promised);
    }

    public static function owed(FailedBoot $last, DateTimeImmutable $dueAt, int $promised): self
    {
        return new self(BootRetryState::Owed, $promised, $last, $dueAt);
    }

    public static function exhausted(FailedBoot $final): self
    {
        return new self(BootRetryState::Exhausted, failure: $final);
    }

    public static function spent(): self
    {
        return new self(BootRetryState::Spent);
    }

    public function isStillAheadAt(DateTimeImmutable $now): bool
    {
        return $this->dueAt() > $now;
    }

    public function failure(): FailedBoot
    {
        return $this->failure ?? throw new LogicException('Only an owed or exhausted boot retry holds a failure.');
    }

    public function dueAt(): DateTimeImmutable
    {
        return $this->dueAt ?? throw new LogicException('Only an owed boot retry has a due time.');
    }
}
