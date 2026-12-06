<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Judgement;
use Intakt\Core\Review\Contract\JudgeRequest;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;

// Runs a real CLI client against a fake CLI on the PATH, so the command line of a first run and of a resume is what the client builds.
final readonly class CliVendor implements Vendor
{
    public function __construct(
        private ModelClientInterface $client,
        private Model $model,
        private Account $account,
    ) {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        assert($request->agentSession instanceof AgentSession);
        $session = $request->agentSession->on($this->account);
        $this->client->request($this->model, ['prompt' => 'Review the change.', 'system_prompt' => 'You review.'], [AgentSession::OPTION => $session])->getData();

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
