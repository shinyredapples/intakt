<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;
use LogicException;

final readonly class BootRetry
{
    private function __construct(
        public BootRetryState $state,
        // Only an owed or exhausted retry has one, because only those answer with an earlier failure.
        private ?FailedBoot $failure = null,
        private ?DateTimeImmutable $dueAt = null,
    ) {
    }

    public static function available(): self
    {
        return new self(BootRetryState::Available);
    }

    public static function owed(FailedBoot $first, DateTimeImmutable $dueAt): self
    {
        return new self(BootRetryState::Owed, $first, $dueAt);
    }

    public static function exhausted(FailedBoot $final): self
    {
        return new self(BootRetryState::Exhausted, $final);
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
