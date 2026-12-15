<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use Closure;
use Intakt\Core\Ai\Contract\Account;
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
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;

// A reviewer that runs a real client against a fake CLI with the session the handler hands it, as the account platform does, so a test sees each start of the CLI; the step runs while the CLI runs, so a test forces what happens before it ends.
final readonly class CommandLineAgent implements Vendor
{
    /**
     * @param Closure(): void $whileRunning
     */
    public function __construct(
        private ModelClientInterface $client,
        private Model $model,
        private Account $account,
        private Closure $whileRunning,
    ) {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        $session = $request->agentSession;
        assert($session instanceof AgentSession);
        $run = $this->client->request($this->model, ['prompt' => 'Review the change.', 'system_prompt' => 'You review.'], [AgentSession::OPTION => $session->on($this->account)]);
        ($this->whileRunning)();
        $run->getData();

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
