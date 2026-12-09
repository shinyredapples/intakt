<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\ClaimStanding;
use Intakt\Core\Lanes\Contract\HeldClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(HeldClaims::class)]
final readonly class SlotHeldClaims implements HeldClaims
{
    public function __construct(
        private BuildSlots $slots,
        private WorkSource $work,
    ) {
    }

    // The slot first, because a released claim needs no forge read, and again after the read, because a release during it would otherwise still answer Held.
    #[Override]
    public function standingOf(SlotClaim $claim): ClaimStanding|DateTimeImmutable
    {
        if (!$this->slots->holdsClaim($claim)) {
            return ClaimStanding::Released;
        }

        $listed = $this->work->stillLists($claim->project, $claim->task);
        if (null === $listed) {
            return ClaimStanding::Unread;
        }

        if (false === $listed) {
            return ClaimStanding::NoLongerEligible;
        }

        return $this->slots->holdsClaim($claim) ? $listed : ClaimStanding::Released;
    }
}
