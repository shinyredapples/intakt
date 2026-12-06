<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\ResolvedModel;
use NoDiscard;

// The interface exists because JobReview, which Plugin/SymfonyAiVendor uses, may use only the module's Contract.
interface JobReviewer
{
    /**
     * @throws VerdictUnreadable
     * @throws ReviewJobFailed
     */
    #[NoDiscard('a verdict that is not read approves nothing')]
    public function review(ReviewRequest $request, JobReview $job, ResolvedModel $model): JobVerdict;
}
