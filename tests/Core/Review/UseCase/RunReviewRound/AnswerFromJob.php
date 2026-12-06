<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\Judgement;
use Intakt\Core\Review\Contract\JudgeRequest;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use LogicException;
use Override;

// Answers from the round's review job as SymfonyAiVendor does for Claude Code, without its usage ledger, so a test follows a job's outcome from the job runner to the reviewer's state.
final class AnswerFromJob implements Vendor
{
    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        $job = $request->job instanceof JobReview ? $request->job : throw new LogicException('The round reviews in its own process.');

        return new VendorReview($job->answerTo($request, new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'))->verdict());
    }

    #[Override]
    public function judge(string $project, JudgeRequest $request): Judgement
    {
        return Judgement::everyBlockingFindingActs($request->findings);
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return true;
    }
}
