<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\CatchUpTaskUnfiled;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The task of a rejection on record that is neither filed nor refused.
#[Exclude]
final readonly class OwedTask
{
    // Both the time a forge gets to recover by itself and the wait between two later tries, because one that refuses for good would otherwise add rows to the ledger every minute without end.
    private const string PATIENCE = '+1 hour';

    public function __construct(
        public CatchUpDue $due,
        public CatchUpEnded $rejection,
        private DateTimeImmutable $rejectedAt,
        // Null in the first hour, because only a later failed try is recorded.
        public ?CatchUpTaskUnfiled $lastFailure,
    ) {
    }

    public function mayBeTriedAt(DateTimeImmutable $now): bool
    {
        return !$this->lastFailure instanceof CatchUpTaskUnfiled || $this->lastFailure->triedAt->modify(self::PATIENCE) <= $now;
    }

    public function isOverdueAt(DateTimeImmutable $now): bool
    {
        return $this->rejectedAt->modify(self::PATIENCE) <= $now;
    }
}
