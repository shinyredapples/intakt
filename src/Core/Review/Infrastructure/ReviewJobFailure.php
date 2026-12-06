<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Platform\Contract\ReportableFailure;
use Intakt\Core\Review\Contract\ReviewJobFailed;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use RuntimeException;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

// The reviewer gave no answer, so a caller treats it as a failed reviewer, never as an approval.
final class ReviewJobFailure extends RuntimeException implements ReportableFailure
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
        // Only for a CLI that exited cleanly without a verdict, which is read like a garbled verdict, so the vendor asks once more as it does for one in the app's own process.
        private readonly ?VerdictUnreadable $unreadable = null,
    ) {
        parent::__construct($message);
    }

    public static function withoutImage(string $project): self
    {
        return new self(sprintf('The project "%s" has no review job image; give it a review_job section with an image.', $project), 'the project has no review job image');
    }

    public static function withoutCli(Provider $provider): self
    {
        return new self(sprintf('No review job runs a reviewer on the provider %s; only claude_code and codex have a CLI in the review image.', $provider->value), sprintf('no review job runs a reviewer on the provider %s', $provider->value));
    }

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
        return new self(sprintf('The review job ended with %d and may have run the reviewer\'s CLI %s.', $exitCode, $provider->value), sprintf('the review job ended with %d', $exitCode), $usage, ReviewJobStage::AfterTheCli);
    }

    /**
     * @param list<TokenUsageInterface> $usage
     */
    public static function cliFailed(Provider $provider, int $status, array $usage): self
    {
        return new self(sprintf('The reviewer\'s CLI %s exited with %d.', $provider->value, $status), sprintf('the reviewer\'s CLI %s exited with %d', $provider->value, $status), $usage, ReviewJobStage::AfterTheCli);
    }

    /**
     * @param list<TokenUsageInterface> $usage
     */
    public static function unreadableAnswer(Provider $provider, array $usage): self
    {
        $inWords = 'the reviewer\'s CLI gave no answer the review job can read';

        return new self(sprintf('The reviewer\'s CLI %s gave no answer the review job can read.', $provider->value), $inWords, $usage, ReviewJobStage::AfterTheCli, VerdictUnreadable::becauseKeySafe($inWords));
    }

    public function asFailed(): ReviewJobFailed
    {
        return new ReviewJobFailed($this->getMessage(), $this->inWords);
    }

    public function asAnswer(): ReviewJobFailed|VerdictUnreadable
    {
        return $this->unreadable ?? $this->asFailed();
    }
}
