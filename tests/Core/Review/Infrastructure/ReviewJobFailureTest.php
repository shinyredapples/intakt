<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Core\Review\Infrastructure\ReviewJobStage;
use Intakt\Core\Review\Infrastructure\UnreadableJobAnswer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\TokenUsage\TokenUsage;

#[CoversClass(ReviewJobFailure::class)]
#[UsesClass(UnreadableJobAnswer::class)]
final class ReviewJobFailureTest extends TestCase
{
    private const string FROM_OUTSIDE = 'OUTSIDE-TEXT';

    /**
     * @return iterable<string, array{ReviewJobFailure, string}>
     */
    public static function failures(): iterable
    {
        yield 'no image' => [ReviewJobFailure::withoutImage(self::FROM_OUTSIDE), 'the project has no review job image'];
        yield 'no CLI' => [ReviewJobFailure::withoutCli(Provider::Anthropic), 'no review job runs a reviewer on its provider'];
        yield 'refused' => [ReviewJobFailure::refused(self::FROM_OUTSIDE), 'the review job refused to run the reviewer'];
        yield 'out of memory' => [ReviewJobFailure::outOfMemory([], ReviewJobStage::AfterTheCli), 'the review job ran out of memory'];
        yield 'out of time' => [ReviewJobFailure::outOfTime([], ReviewJobStage::AfterTheCli), 'the review job ran out of time'];
        yield 'no result' => [ReviewJobFailure::withoutResult(), 'the review job left an output the runner refuses to read'];
        yield 'no CLI exit' => [ReviewJobFailure::withoutCliExit(Provider::ClaudeCode, []), 'the review job did not report how the reviewer\'s CLI exited'];
        yield 'ended' => [ReviewJobFailure::ended(Provider::ClaudeCode, 2, []), 'the review job failed after the reviewer\'s CLI may have run'];
        yield 'CLI failed' => [ReviewJobFailure::cliFailed(Provider::ClaudeCode, 1, []), 'the reviewer\'s CLI in the review job failed'];
        yield 'unreadable on an account error' => [ReviewJobFailure::onAccountError(new UnreadableJobAnswer(Provider::Codex), new RateLimitExceededException(errorMessage: self::FROM_OUTSIDE)), 'the reviewer\'s CLI in the review job ended on an account error'];
        yield 'token expired' => [ReviewJobFailure::tokenExpired(Provider::Codex, []), 'the reviewer\'s CLI in the review job was refused for an expired access token'];
    }

    #[DataProvider('failures')]
    public function testEachWayAJobEndsHasItsOwnFixedWords(ReviewJobFailure $failure, string $words): void
    {
        self::assertSame($words, $failure->keySafeInWords());
    }

    public function testAnAccountErrorChangesNothingElseOfTheFailureItIsAddedTo(): void
    {
        $spent = new TokenUsage(promptTokens: 10);
        $limit = new RateLimitExceededException();
        $ended = ReviewJobFailure::outOfTime([$spent], ReviewJobStage::AfterTheCli);

        $failure = ReviewJobFailure::onAccountError($ended, $limit);

        self::assertSame([$ended->getMessage(), $ended->keySafeInWords(), [$spent], ReviewJobStage::AfterTheCli], [$failure->getMessage(), $failure->keySafeInWords(), $failure->usage, $failure->stage]);
        self::assertSame([null, $limit], [$ended->accountError(), $failure->accountError()]);
    }

    public function testTheWordsOfARefusalHoldNoneOfTheReasonFromTheJobsLog(): void
    {
        $failure = ReviewJobFailure::refused(self::FROM_OUTSIDE);

        self::assertStringContainsString(self::FROM_OUTSIDE, $failure->getMessage());
        self::assertStringNotContainsString(self::FROM_OUTSIDE, $failure->keySafeInWords());
    }
}
