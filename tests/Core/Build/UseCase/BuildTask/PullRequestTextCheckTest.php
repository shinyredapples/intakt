<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\PrePushResult;
use Intakt\Core\Build\UseCase\BuildTask\PullRequestTextCheck;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\HandBack\Contract\FailedPullRequestText;
use Intakt\Core\HandBack\Contract\MissingEvidenceItems;
use Intakt\Core\HandBack\Contract\PullRequestTextOutcome;
use Intakt\Core\HandBack\Contract\PullRequestTextRound;
use Intakt\Core\HandBack\Contract\PullRequestTextRoute;
use Intakt\Core\HandBack\Contract\PullRequestTextTask;
use Intakt\Core\HandBack\Contract\PullRequestTextTaskRefused;
use Intakt\Core\HandBack\Contract\PullRequestTextVerdict;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PullRequestTextCheck::class)]
#[UsesClass(PullRequestTextTask::class)]
#[UsesClass(PullRequestTextTaskRefused::class)]
#[UsesClass(BuildTaskRequest::class)]
#[UsesClass(PrePushResult::class)]
#[UsesClass(FailedPullRequestText::class)]
#[UsesClass(PullRequestTextOutcome::class)]
#[UsesClass(MissingEvidenceItems::class)]
final class PullRequestTextCheckTest extends TestCase
{
    public function testARepositoryThatCannotBeFoundIsTheFailureOfTheStep(): void
    {
        $failure = $this->check('/nonexistent/mirror', self::createStub(PullRequestTextRound::class))->failureOf($this->request(), 'task', 'body');

        self::assertEquals(new PrePushResult('the repository "/nonexistent/mirror" cannot be found', null), $failure);
    }

    public function testATextSentBackToTheBuilderFailsForFailedChecks(): void
    {
        $round = self::createStub(PullRequestTextRound::class);
        $round->method('route')->willReturn(new FailedPullRequestText(new PullRequestTextOutcome(PullRequestTextVerdict::MissingEvidenceReference, 2, new MissingEvidenceItems(2), 40), PullRequestTextRoute::SentBack));

        $result = $this->check(__DIR__, $round)->failureOf($this->request(), 'task', 'body');

        self::assertEquals(new PrePushResult('the pull request text is sent back to the builder: '.PullRequestTextVerdict::MissingEvidenceReference->reason().'; missing: '.new MissingEvidenceItems(2)->references(), null, cause: OutcomeCause::FailedChecks), $result);
    }

    public function testATextMissHandedToTheReviewersIsNoFailure(): void
    {
        $round = self::createStub(PullRequestTextRound::class);
        $round->method('route')->willReturn(new FailedPullRequestText(new PullRequestTextOutcome(PullRequestTextVerdict::MissingEvidenceReference, 2, new MissingEvidenceItems(2), 40), PullRequestTextRoute::ToReviewers));

        self::assertNull($this->check(__DIR__, $round)->failureOf($this->request(), 'task', 'body'));
    }

    public function testABareInvalidArgumentExceptionFromTheRoundPassesThrough(): void
    {
        $round = self::createStub(PullRequestTextRound::class);
        $round->method('route')->willThrowException(new InvalidArgumentException('a bug in the round'));

        $this->expectExceptionObject(new InvalidArgumentException('a bug in the round'));

        $this->check(__DIR__, $round)->failureOf($this->request(), 'task', 'body');
    }

    private function check(string $mirror, PullRequestTextRound $round): PullRequestTextCheck
    {
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('mirrorOf')->willReturn($mirror);

        return new PullRequestTextCheck($checkout, $round);
    }

    private function request(): BuildTaskRequest
    {
        return new BuildTaskRequest('acme', 7, 'remote', 'task-7', '/clone', 'image');
    }
}
