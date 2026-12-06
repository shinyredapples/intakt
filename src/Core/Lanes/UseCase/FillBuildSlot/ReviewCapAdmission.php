<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\WorkSource\Contract\Task;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Every refusal and every urgent-only fill is logged, because a free slot beside waiting work is otherwise indistinguishable from a lane with nothing to build. One urgent build at a time may start past a full cap (docs/design/05-architecture/03-choosing-work.md, step 5).
final readonly class ReviewCapAdmission
{
    private ReviewCap $cap;

    public function __construct(
        private ReviewLaneHeads $reviewLane,
        #[Autowire(param: LanesServices::REVIEW_CAP)]
        int $cap,
        private LoggerInterface $logger,
        private BuildSlots $slots,
    ) {
        $this->cap = new ReviewCap($cap);
    }

    // Read before a walk, so a full cap whose one urgent build already runs asks no work source, and a full cap without one asks only for urgent work.
    public function admissionInto(int $slot): CapAdmission
    {
        $headsInFlight = $this->reviewLane->waits();

        if ($this->cap->admitsABuildBeside($headsInFlight)) {
            return CapAdmission::WithinTheCap;
        }

        if ($this->slots->holdABuildPastTheReviewCap()) {
            return $this->refused($slot, $headsInFlight);
        }

        $this->logger->info('A build slot takes only urgent work while the review cap is full.', $this->context($slot, $headsInFlight));

        return CapAdmission::PastTheCap;
    }

    // Read again inside the claim's transaction after the admission lock, so two slots never pass the cap on one reading and a head whose CI finished since the walk counts.
    public function admissionOf(int $slot, Task $task): CapAdmission
    {
        $headsInFlight = $this->reviewLane->waits();

        if ($this->cap->admitsABuildBeside($headsInFlight)) {
            return CapAdmission::WithinTheCap;
        }

        if ($task->isUrgent() && !$this->slots->holdABuildPastTheReviewCap()) {
            return CapAdmission::PastTheCap;
        }

        return $this->refused($slot, $headsInFlight);
    }

    /**
     * @param list<HeadWait> $headsInFlight
     */
    private function refused(int $slot, array $headsInFlight): CapAdmission
    {
        $this->logger->info('A build slot stays free while the review cap is full.', $this->context($slot, $headsInFlight));

        return CapAdmission::Full;
    }

    /**
     * @param list<HeadWait> $headsInFlight
     *
     * @return array<string, int>
     */
    private function context(int $slot, array $headsInFlight): array
    {
        return ['slot' => $slot, 'review_cap' => $this->cap->heads, 'heads_in_flight' => count($headsInFlight)];
    }
}
