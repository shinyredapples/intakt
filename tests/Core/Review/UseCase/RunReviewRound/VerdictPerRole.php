<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;
use Throwable;

// Stands in for a vendor because a test must never reach a provider. It answers by the reviewer's role prompt, so a verdict belongs to one reviewer whatever order the messages arrive in; the briefs and the call log show what each reviewer was told and which reviewers ran. A failure can be named per role prompt too, so one reviewer of a round can fail beside another that answers.
final class VerdictPerRole implements Vendor
{
    public int $calls = 0;

    /** @var array<string, ReviewBrief> */
    public array $briefs = [];

    /** @var list<string> */
    public array $conversations = [];

    /** @var list<?string> */
    public array $rounds = [];

    /** @var list<?JobReview> */
    public array $jobs = [];

    /**
     * @param array<string, Verdict>   $verdicts
     * @param array<string, Throwable> $failures
     */
    public function __construct(
        private readonly array $verdicts = [],
        private readonly ?Throwable $failure = null,
        private readonly Verdict $otherwise = new Verdict(Decision::Approve, [], [], []),
        private readonly array $failures = [],
    ) {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        ++$this->calls;
        $this->conversations[] = $request->conversation->id->toRfc4122();
        $this->rounds[] = $request->conversation->round?->toRfc4122();
        $this->jobs[] = $request->job;
        $this->briefs[$request->conversation->rolePrompt] = $request->brief;

        $failure = $this->failures[$request->conversation->rolePrompt] ?? $this->failure;

        return $failure instanceof Throwable ? throw $failure : new VendorReview($this->verdicts[$request->conversation->rolePrompt] ?? $this->otherwise);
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
