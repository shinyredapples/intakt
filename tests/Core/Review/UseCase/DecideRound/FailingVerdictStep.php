<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\DecideRound;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use LogicException;
use Override;
use Throwable;

// A double of its own, because the limits a vendor account throws must reach the handler unchanged to show which of them it retries.
final readonly class FailingVerdictStep implements Vendor
{
    public function __construct(private Throwable $failure)
    {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        throw new LogicException('This vendor only judges.');
    }

    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        throw $this->failure;
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return true;
    }
}
