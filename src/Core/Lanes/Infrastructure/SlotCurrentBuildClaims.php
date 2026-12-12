<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CurrentBuildClaims::class)]
final readonly class SlotCurrentBuildClaims implements CurrentBuildClaims
{
    public function __construct(
        private BuildSlots $slots,
    ) {
    }

    // Under the admission lock, because on a row-locking database a claim that read the holds before a hold committed may still commit after it; the lock waits for that claim, so it is counted.
    #[Override]
    public function held(): array
    {
        $claims = [];
        $this->slots->inOneTransaction(function () use (&$claims): bool {
            $this->slots->lockAdmission();
            $claims = $this->slots->claims();

            return true;
        });

        /** @var list<SlotClaim> $claims */
        return $claims;
    }
}
