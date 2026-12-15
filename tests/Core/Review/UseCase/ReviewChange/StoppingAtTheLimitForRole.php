<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Override;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;

// One role stops at the output limit on every call, because the real vendor throws it once its single retry is also stopped.
final readonly class StoppingAtTheLimitForRole implements Vendor
{
    private VerdictPerRole $others;

    /**
     * @param array<string, Verdict> $verdicts
     */
    public function __construct(private string $rolePrompt, array $verdicts = [])
    {
        $this->others = new VerdictPerRole($verdicts);
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        if ($this->rolePrompt === $request->conversation->rolePrompt) {
            throw new MaxOutputTokensException('Truncated at the output limit.');
        }

        return $this->others->review($project, $tier, $request);
    }

    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        return VerdictStepCall::everyBlockingFindingActs($request->findings);
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return true;
    }
}
