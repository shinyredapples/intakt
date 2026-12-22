<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\LockedBeforeTheCall;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;
use PDOException;

// A vendor whose first reviews meet a lock before any model is asked, so a test can force how often a reviewer is locked out.
final class LockedFirstCalls implements Vendor
{
    public private(set) int $refused = 0;

    public function __construct(private readonly Vendor $inner, private readonly int $times)
    {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        if ($this->refused < $this->times) {
            ++$this->refused;

            throw new LockedBeforeTheCall(new LockWaitTimeoutException(Exception::new(new PDOException('database is locked')), null));
        }

        return $this->inner->review($project, $tier, $request);
    }

    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        return $this->inner->verdictStep($project, $request);
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return $this->inner->mapsAModelTo($project, $tier);
    }
}
