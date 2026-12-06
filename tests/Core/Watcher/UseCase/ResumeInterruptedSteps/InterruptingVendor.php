<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\Judgement;
use Intakt\Core\Review\Contract\JudgeRequest;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;
use RuntimeException;

// Stores a session and then ends without a result, because that is what a CLI cut off by the network leaves.
final class InterruptingVendor implements Vendor
{
    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        assert($request->agentSession instanceof AgentSession);
        $request->agentSession->on(new Account(Provider::ClaudeCode, Account::DEFAULT))->record('session-1');

        throw new RuntimeException('The stream ended before its result.');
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
