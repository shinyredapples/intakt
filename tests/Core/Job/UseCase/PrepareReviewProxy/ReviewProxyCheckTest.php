<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\UseCase\PrepareReviewProxy;

use Intakt\Core\Ai\Contract\ProjectNames;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\PrepareReviewProxy;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\PrepareReviewProxyHandler;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\ReviewProxyCheck;
use Intakt\Tests\Core\Job\MismatchedReviewProxy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[CoversClass(ReviewProxyCheck::class)]
#[CoversClass(ReviewProxyUnavailable::class)]
#[CoversClass(PrepareReviewProxy::class)]
#[CoversClass(PrepareReviewProxyHandler::class)]
#[CoversClass(EgressProxyImage::class)]
#[UsesClass(DockerEngine::class)]
#[UsesClass(DockerEngineFailed::class)]
final class ReviewProxyCheckTest extends TestCase
{
    private MismatchedReviewProxy $proxy;

    public function testAnImageOfAnEarlierReleaseIsAProblemWithTheCommandThatBuildsThisReleases(): void
    {
        $problem = $this->check()->problem();

        self::assertSame('docker build -t '.MismatchedReviewProxy::releaseImage().' docker/egress-proxy', $problem?->command);
        self::assertStringContainsString((string) $problem?->command, $problem->detail ?? '');
    }

    public function testLookingForAProblemNeitherBuildsNorQueuesAnything(): void
    {
        $this->check()->problem();

        self::assertSame([[], []], [$this->proxy->queued, $this->proxy->engine->images->asked()]);
    }

    public function testAReviewIsRefusedAndOneBuildIsQueuedHoweverManyAsk(): void
    {
        self::assertInstanceOf(ReviewProxyUnavailable::class, $this->refusal());
        self::assertInstanceOf(ReviewProxyUnavailable::class, $this->refusal());

        self::assertEquals([new PrepareReviewProxy()], $this->proxy->queued);
        self::assertSame([], $this->proxy->engine->images->asked());
    }

    public function testReviewsStartOnceTheQueuedBuildMadeTheReleasesImage(): void
    {
        $this->refusal();

        $this->proxy->runTheQueuedBuild();

        self::assertNull($this->refusal());
        self::assertNull($this->check()->problem());
        self::assertSame([MismatchedReviewProxy::releaseImage()], $this->proxy->engine->images->asked());
    }

    public function testAFailedBuildIsLoggedWithItsReasonAndTheNextReviewQueuesItAgain(): void
    {
        $this->proxy->engine->images->failBuildsWith('no route to host');
        $this->refusal();
        $log = new BufferingLogger();

        $this->proxy->runTheQueuedBuild($log);
        $this->refusal();

        $lines = $log->cleanLogs();
        self::assertSame(['warning'], array_column($lines, 0));
        self::assertStringContainsString('no route to host', $lines[0][2]['reason']);
        self::assertCount(1, $this->proxy->queued);
    }

    public function testAProjectWhoseReviewersRunInNoJobIsNotRefused(): void
    {
        $this->check()->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_PROCESS);

        self::assertSame([], $this->proxy->queued);
    }

    public function testAnInstallWithoutReviewsInJobsAsksNoEngine(): void
    {
        self::assertNull($this->check(MismatchedReviewProxy::PROJECT_IN_PROCESS)->problem());
        self::assertSame([], $this->proxy->engine->sockets());
    }

    public function testAnEngineThatDoesNotAnswerRefusesReviewsWithItsReasonAndNamesNoBuild(): void
    {
        $this->proxy->engine->goDown();

        $refusal = $this->refusal();

        self::assertNull($refusal?->command);
        self::assertStringContainsString('Connection refused', $refusal?->getMessage() ?? '');
        self::assertSame([], $this->proxy->queued);
    }

    public function testSourcesThatCannotBeReadRefuseReviewsAndNameNoBuild(): void
    {
        $this->proxy = new MismatchedReviewProxy(__DIR__.'/absent');

        $refusal = $this->refusal();

        self::assertNull($refusal?->command);
        self::assertStringContainsString('cannot be read', $refusal?->getMessage() ?? '');
        self::assertSame([], $this->proxy->queued);
    }

    protected function setUp(): void
    {
        $this->proxy = new MismatchedReviewProxy();
    }

    private function check(string ...$projects): ReviewProxyCheck
    {
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('projects')->willReturn(new ProjectNames(...([] === $projects ? [MismatchedReviewProxy::PROJECT_IN_PROCESS, MismatchedReviewProxy::PROJECT_IN_JOBS] : $projects)));

        return $this->proxy->check($tiers);
    }

    private function refusal(): ?ReviewProxyUnavailable
    {
        try {
            $this->check()->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS);
        } catch (ReviewProxyUnavailable $refusal) {
            return $refusal;
        }

        return null;
    }
}
