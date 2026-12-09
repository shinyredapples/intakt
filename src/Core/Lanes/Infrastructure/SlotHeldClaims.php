<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Contract\ClaimStanding;
use Intakt\Core\Lanes\Contract\HeldClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsAlias(HeldClaims::class)]
final readonly class SlotHeldClaims implements HeldClaims
{
    // The reason a parked task shows, so the Maintainer reads why its slot was given back before any build ran.
    public const string NO_LONGER_ELIGIBLE = 'the task is no longer eligible';

    public function __construct(
        private BuildSlots $slots,
        private WorkSource $work,
        private MessageBusInterface $bus,
    ) {
    }

    // The slot first, because a released claim needs no forge read.
    #[Override]
    public function standingOf(SlotClaim $claim): ClaimStanding
    {
        if (!$this->slots->holdsClaim($claim)) {
            return ClaimStanding::Released;
        }

        $listed = $this->work->stillLists($claim->project, $claim->task);
        if (null === $listed) {
            return ClaimStanding::Unread;
        }

        if ($listed) {
            return ClaimStanding::Held;
        }

        $this->bus->dispatch(new ReleaseBuildSlot($claim->project, $claim->slot, $claim->task, self::NO_LONGER_ELIGIBLE));

        return ClaimStanding::NoLongerEligible;
    }
}
