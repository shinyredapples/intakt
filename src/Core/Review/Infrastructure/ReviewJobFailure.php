<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Platform\Contract\ReportableFailure;
use Intakt\Core\Review\Contract\ReviewJobFailed;
use Override;
use RuntimeException;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

// The reviewer gave no answer, so a caller treats it as a failed reviewer, never as an approval.
final class ReviewJobFailure extends RuntimeException implements ReportableFailure, ReviewJobFailed
{
    /**
     * @param list<TokenUsageInterface> $usage
     */
    private function __construct(
        string $message,
        private readonly string $inWords,
        // What the CLI reported before it failed, because those tokens were spent all the same; empty when it reported none or never ran.
        public readonly array $usage = [],
        public readonly ReviewJobStage $stage = ReviewJobStage::BeforeTheCli,
        private readonly RateLimitExceededException|AuthenticationException|EveryAccountCoolingDown|null $accountError = null,
    ) {
        parent::__construct($message);
    }

    public static function withoutImage(string $project): self
    {
        return new self(sprintf('The project "%s" has no review job image; give it a review_job section with an image.', $project), 'the project has no review job image');
    }

    public static function withoutCli(Provider $provider): self
    {
        return new self(sprintf('No review job runs a reviewer on the provider %s; only claude_code and codex have a CLI in the review image.', $provider->value), 'no review job runs a reviewer on its provider');
    }

    // The reason comes from the job's log, so it stays in the message and never in the recorded words.
    public static function refused(string $reason): self
    {
        return new self(sprintf('The review job refused to run the reviewer: %s.', $reason), 'the review job refused to run the reviewer');
    }

    /**
     * @param list<TokenUsageInterface> $usage
     */
    public static function outOfMemory(array $usage, ReviewJobStage $stage): self
    {
        return new self('The review job ran out of memory.', 'the review job ran out of memory', $usage, $stage);
    }

    /**
     * @param list<TokenUsageInterface> $usage
     */
    public static function outOfTime(array $usage, ReviewJobStage $stage): self
    {
        return new self('The review job ran out of time.', 'the review job ran out of time', $usage, $stage);
    }

    // After the CLI, because without the output nothing shows whether the CLI ran, and a call taken as free could have been paid.
    public static function withoutResult(): self
    {
        return new self('The review job left an output the runner refuses to read.', 'the review job left an output the runner refuses to read', stage: ReviewJobStage::AfterTheCli);
    }

    /**
     * @param list<TokenUsageInterface> $usage
     */
    public static function withoutCliExit(Provider $provider, array $usage): self
    {
        return new self(sprintf('The review job did not report how the reviewer\'s CLI %s exited.', $provider->value), 'the review job did not report how the reviewer\'s CLI exited', $usage, ReviewJobStage::AfterTheCli);
    }

    /**
     * @param list<TokenUsageInterface> $usage
     */
    public static function ended(Provider $provider, int $exitCode, array $usage): self
    {
        return new self(sprintf('The review job ended with %d and may have run the reviewer\'s CLI %s.', $exitCode, $provider->value), 'the review job failed after the reviewer\'s CLI may have run', $usage, ReviewJobStage::AfterTheCli);
    }

    // A failure even when the CLI ended cleanly, because an expiry that no refresh mended is the account's, and a new job would only meet it again.
    /**
     * @param list<TokenUsageInterface> $usage
     */
    public static function tokenExpired(Provider $provider, array $usage): self
    {
        return new self(sprintf('The reviewer\'s CLI %s was refused because its access token expired.', $provider->value), 'the reviewer\'s CLI in the review job was refused for an expired access token', $usage, ReviewJobStage::AfterTheCli);
    }

    /**
     * @param list<TokenUsageInterface> $usage
     */
    public static function cliFailed(Provider $provider, int $status, array $usage): self
    {
        return new self(sprintf('The reviewer\'s CLI %s exited with %d.', $provider->value, $status), 'the reviewer\'s CLI in the review job failed', $usage, ReviewJobStage::AfterTheCli);
    }

    // With the usage and stage the job ended with, because they settle the call whatever the account does next. An unreadable answer becomes a failure, because the vendor would try it again in a new job on the same account.
    public static function onAccountError(self|UnreadableJobAnswer $ended, RateLimitExceededException|AuthenticationException|EveryAccountCoolingDown $error): self
    {
        $inWords = $ended instanceof self ? $ended->inWords : 'the reviewer\'s CLI in the review job ended on an account error';

        return new self($ended->getMessage(), $inWords, $ended->usage, $ended->stage, $error);
    }

    #[Override]
    public function keySafeInWords(): string
    {
        return $this->inWords;
    }

    #[Override]
    public function accountError(): RateLimitExceededException|AuthenticationException|EveryAccountCoolingDown|null
    {
        return $this->accountError;
    }
}
