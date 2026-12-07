<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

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

    public function admitsABuildInto(int $slot): bool
    {
        if ($this->isWithinTheCap()) {
            return true;
        }

        $this->staysFree($slot);

        return false;
    }

    public function isWithinTheCap(): bool
    {
        return $this->cap->admitsABuildBeside($this->reviewLane->waits());
    }

    public function staysFree(int $slot): void
    {
        $headsInFlight = $this->reviewLane->waits();

        $this->logger->info('A build slot stays free while the review cap is full.', ['slot' => $slot, 'review_cap' => $this->cap->heads, 'heads_in_flight' => count($headsInFlight)]);
    }
}
