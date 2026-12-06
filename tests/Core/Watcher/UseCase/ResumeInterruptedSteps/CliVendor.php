<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Infrastructure\ConfinedClaudeCodeClient;
use Intakt\Core\Ai\Infrastructure\IsolatedClaudeCodeCli;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Judgement;
use Intakt\Core\Review\Contract\JudgeRequest;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;
use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;

// Runs the real Claude Code client against a fake CLI on the PATH, so the command line of a first run and of a resume is what the client builds.
final readonly class CliVendor implements Vendor
{
    public function __construct(private string $home)
    {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        assert($request->agentSession instanceof AgentSession);
        $session = $request->agentSession->on(new Account(Provider::ClaudeCode, Account::DEFAULT));
        $client = new ConfinedClaudeCodeClient(new IsolatedClaudeCodeCli($this->home, 'login'));
        $client->request(new ClaudeCode('sonnet'), ['prompt' => 'Review the change.', 'system_prompt' => 'You review.'], [AgentSession::OPTION => $session])->getData();

        return new VendorReview(new Verdict(Decision::Approve, [], [], []));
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
