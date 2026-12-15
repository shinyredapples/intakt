<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;

// A command-line agent scripted call by call, so a test sees the session each call was given and decides what the call does with it.
final class SessionCalls implements Vendor
{
    /** @var list<AgentSession> */
    public array $sessions = [];

    /**
     * @param list<Closure(AgentSession): void> $calls
     */
    public function __construct(
        private array $calls,
    ) {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        $session = $request->agentSession;
        assert($session instanceof AgentSession);
        $this->sessions[] = $session;
        $call = array_shift($this->calls);
        assert($call instanceof Closure);
        $call($session);

        return new VendorReview(new Verdict(Decision::Approve, [], [], []));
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
