<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Throwable;

// What a failed review job tells the log beside its failure, never instead of it, because the caller settles the call by the failure's usage and stage.
#[Exclude]
final readonly class ReviewJobWarnings
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    // Logged only, because the failure is recorded in fixed words that hold none of the CLI's text, so nothing else would tell a lost login from an outage.
    public function ofAClaudeCodeError(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobOutput $output, ReviewJobFailure|UnreadableJobAnswer $failure): void
    {
        if (Provider::ClaudeCode !== $request->model->provider) {
            return;
        }

        $reason = ReviewJobAnswer::claudeCodeErrorIn($output->contents(ReviewJob::ANSWER) ?? '', $request->withoutLogin(...));

        if (null !== $reason) {
            $this->warned('The reviewer\'s Claude Code CLI in the review job of {project} reported an error: {reason}', ['project' => $request->project, 'reviewer' => $request->reviewer, 'reason' => $reason, 'exception' => $failure]);
        }
    }

    // With the project and the reviewer, because the engine's own words name only its container, which is gone by now.
    public function ofAFailedEngine(#[SensitiveParameter] ReviewJobRequest $request, DockerEngineFailed $failure): void
    {
        $this->warned('The container engine failed the review job of {project}: {reason}', ['project' => $request->project, 'reviewer' => $request->reviewer, 'reason' => $failure->keySafeReason, 'exception' => $failure]);
    }

    // In the words of every other failed account, because the owner looks for one line whichever way the account was used.
    public function ofASpentPlan(Account $account): void
    {
        $this->warned('Account {account} failed.', ['account' => $account->key(), 'failure' => ClaudeCodeJobEvents::SPENT_PLAN]);
    }

    public function ofAnUnwrittenCooldown(Account $account, Throwable $unwritten): void
    {
        $this->warned('The cooldown of account {account} after a review job failed was not written.', ['account' => $account->key(), 'exception' => $unwritten]);
    }

    // False when the logger throws: its exception is dropped, because it would replace the job's failure, and nothing is left to report it with.
    /**
     * @param array<string, mixed> $context
     */
    private function warned(string $message, array $context): bool
    {
        try {
            $this->logger->warning($message, $context);
            // Boundary: the job's failure, which a logger that cannot write must not replace.
        } catch (Throwable) {
            return false;
        }

        return true;
    }
}
