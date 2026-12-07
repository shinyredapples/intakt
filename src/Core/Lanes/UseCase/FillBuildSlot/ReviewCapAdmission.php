<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

// Every refusal is logged, because a free slot beside waiting work is otherwise indistinguishable from a lane with nothing to build.
final readonly class ReviewCapAdmission
{
    private ReviewCap $cap;

    public function __construct(
        private ReviewLaneHeads $reviewLane,
        #[Autowire(param: LanesServices::REVIEW_CAP)]
        int $cap,
        private LoggerInterface $logger,
    ) {
        $this->cap = new ReviewCap($cap);
    }

    public function isWithinTheCap(): bool
    {
        return $this->cap->admitsABuildBeside($this->reviewLane->waits());
    }

    // The mark of an earlier urgent build past the cap holds the next one back, so one urgent build at a time starts past a full cap.
    public function admissionBeside(BuildSlots $slots): CapAdmission
    {
        return match (true) {
            $this->isWithinTheCap() => CapAdmission::WithinTheCap,
            $slots->holdsABuildPastTheReviewCap() => CapAdmission::Full,
            default => CapAdmission::UrgentOnly,
        };
    }

    // Called inside the claim's transaction, so a claim rolled back leaves no mark.
    public function markWhenPastTheCap(CapAdmission $admission, BuildSlots $slots, int $slot, Uuid $start): void
    {
        if (CapAdmission::UrgentOnly !== $admission) {
            return;
        }

        $slots->holdABuildPastTheReviewCap($slot, $start);
    }

    // A walk that ended without a claim leaves no project, unless it asked for urgent work only: then no claim read the cap again, and a head that left the review lane during the walk would leave the normal work it passed over beside a free slot, so the cap is read once more and, open, hands the contenders to a normal walk.
    /**
     * @param list<string> $contenders
     *
     * @return list<string>
     */
    public function contendersLeftAfter(Walk $walk, array $contenders): array
    {
        if (!$walk->isUrgentOnly()) {
            return [];
        }

        if ($this->isWithinTheCap()) {
            return $contenders;
        }

        $this->staysFree($walk->slot);

        return [];
    }

    public function staysFree(int $slot): void
    {
        $headsInFlight = $this->reviewLane->waits();

        $this->logger->info('A build slot stays free while the review cap is full.', ['slot' => $slot, 'review_cap' => $this->cap->heads, 'heads_in_flight' => count($headsInFlight)]);
    }
}
