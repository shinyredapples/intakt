<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildHolds;
use Override;
use Psr\Log\NullLogger;

// No pause or drain in effect, because the tests of the share order and the claims must not depend on the install's holds.
final class NoHolds
{
    public static function forBuilds(): BuildHolds
    {
        return new BuildHolds(new class implements Holds {
            #[Override]
            public function coolDown(Account $account, DateTimeImmutable $resetsAt): ReadingOutcome
            {
                return ReadingOutcome::Recorded;
            }

            #[Override]
            public function hold(SharedHold $hold, DateTimeImmutable $until): void
            {
            }

            #[Override]
            public function isCoolingDown(Account $account): bool
            {
                return false;
            }

            #[Override]
            public function coolingDownUntil(Account $account): ?DateTimeImmutable
            {
                return null;
            }

            #[Override]
            public function sharedInEffect(): array
            {
                return [];
            }

            #[Override]
            public function closesRounds(): bool
            {
                return false;
            }
        }, new NullLogger());
    }
}
