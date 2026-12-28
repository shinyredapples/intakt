<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\UseCase\PrepareReviewProxy;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\PrepareReviewProxy;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\PrepareReviewProxyHandler;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\ReviewProxyCheck;
use Intakt\Tests\Core\Job\MismatchedReviewProxy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
#[UsesClass(TierPlatform::class)]
final class ReviewProxyCheckTest extends TestCase
{
    private MismatchedReviewProxy $proxy;

    public function testAnImageOfAnEarlierReleaseIsAProblemWithTheCommandThatBuildsThisReleases(): void
    {
        $command = 'docker build -t '.MismatchedReviewProxy::releaseImage().' docker/egress-proxy';

        $problem = $this->check()->problem();

        self::assertInstanceOf(ReviewProxyUnavailable::class, $problem);
        self::assertSame($command, $problem->command);
        self::assertStringContainsString($command, $problem->detail);
    }

    public function testLookingForAProblemNeitherBuildsNorQueuesAnything(): void
    {
        $this->check()->problem();

        self::assertSame([[], []], [$this->proxy->queued, $this->proxy->engine->images->asked()]);
    }

    public function testAReviewIsRefusedAndOneBuildIsQueuedHoweverManyAsk(): void
    {
        self::assertInstanceOf(ReviewProxyUnavailable::class, $this->refusal());
        $this->refusal();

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

        $lines = json_encode($log->cleanLogs(), JSON_THROW_ON_ERROR);
        self::assertStringStartsWith('[["warning"', $lines);
        self::assertStringContainsString('no route to host', $lines);
        self::assertCount(1, $this->proxy->queued);
    }

    public function testAnInstallWithoutAnEngineRefusesNoReview(): void
    {
        $this->proxy->check(engine: null)->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS, Tier::Standard);

        self::assertSame([[], []], [$this->proxy->queued, $this->proxy->engine->sockets()]);
    }

    public function testARoundIsNotRefusedForACliTierThatNoneOfItsReviewersRunsOn(): void
    {
        $check = $this->checkOfAnApiAndACliTier();

        $check->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS, Tier::Standard);

        self::assertSame([], $this->proxy->queued);
        self::assertInstanceOf(ReviewProxyUnavailable::class, $check->problem());
    }

    public function testARoundWithOneReviewerOnACliTierIsRefused(): void
    {
        $check = $this->checkOfAnApiAndACliTier();

        $this->expectException(ReviewProxyUnavailable::class);

        $check->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS, Tier::Standard, Tier::Strong);
    }

    public function testAReviewerIsRefusedOnACliTierThatNoPanelReachesAnyMore(): void
    {
        $check = $this->checkOfAnApiAndACliTier();
        $this->proxy->reviewerTiers = [Tier::Standard];

        $this->expectException(ReviewProxyUnavailable::class);

        $check->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS, Tier::Strong);
    }

    public function testAProjectIsRefusedBeforeItsPanelIsKnownOnlyWhenEveryPanelNeedsTheImage(): void
    {
        $this->checkOfAnApiAndACliTier()->requireReadyForEveryPanelOf(MismatchedReviewProxy::PROJECT_IN_JOBS);
        self::assertSame([], $this->proxy->queued);
        $this->proxy->reviewerTiers = [Tier::Strong];

        try {
            $this->proxy->check(MismatchedReviewProxy::tiersOfAnApiAndACli())->requireReadyForEveryPanelOf(MismatchedReviewProxy::PROJECT_IN_JOBS);
            self::fail('A project whose every panel needs the image was not refused.');
        } catch (ReviewProxyUnavailable) {
            self::assertEquals([new PrepareReviewProxy()], $this->proxy->queued);
        }
    }

    public function testAProjectWithoutReviewersInJobsIsNotRefusedBeforeItsPanelIsKnown(): void
    {
        $this->check()->requireReadyForEveryPanelOf(MismatchedReviewProxy::PROJECT_IN_PROCESS);

        self::assertSame([], $this->proxy->queued);
    }

    public function testABuildThatARollbackTookIsQueuedAgainOnce(): void
    {
        $refusal = $this->refusal();
        self::assertInstanceOf(ReviewProxyUnavailable::class, $refusal);
        $this->proxy->queued = [];

        $this->check()->queueBuildAfter($refusal);
        $this->check()->queueBuildAfter($refusal);

        self::assertEquals([new PrepareReviewProxy()], $this->proxy->queued);
    }

    public function testNoBuildIsQueuedAfterARefusalThatNoBuildWouldEnd(): void
    {
        $this->proxy->engine->goDown();
        $refusal = $this->refusal();
        self::assertInstanceOf(ReviewProxyUnavailable::class, $refusal);

        $this->check()->queueBuildAfter($refusal);

        self::assertSame([], $this->proxy->queued);
    }

    public function testAnInstallWithoutReviewsInJobsAsksNoEngine(): void
    {
        self::assertNull($this->proxy->check(MismatchedReviewProxy::tiersOf(MismatchedReviewProxy::PROJECT_IN_PROCESS))->problem());
        self::assertSame([], $this->proxy->engine->sockets());
    }

    public function testAStartBetweenAnothersLookAtTheQueueAndItsBuildQueuesNoSecondBuild(): void
    {
        $other = null;
        $this->proxy->afterTheNextLook = function () use (&$other): void {
            $other = $this->refusal();
        };

        $this->refusal();

        self::assertInstanceOf(ReviewProxyUnavailable::class, $other);
        self::assertEquals([new PrepareReviewProxy()], $this->proxy->queued);
    }

    public function testATierWhoseDisabledCliIsReplacedByAnApiProviderIsNotRefused(): void
    {
        $check = $this->proxy->check(MismatchedReviewProxy::tiersAnsweredBy(Provider::Anthropic));

        $check->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS, Tier::Standard);

        self::assertNull($check->problem());
        self::assertSame([], $this->proxy->queued);
    }

    public function testATierWhoseDisabledCliIsReplacedByAnotherCliStillWaits(): void
    {
        $check = $this->proxy->check(MismatchedReviewProxy::tiersAnsweredBy(Provider::Codex));

        self::assertInstanceOf(ReviewProxyUnavailable::class, $check->problem());
    }

    public function testACodexTierWithoutALoginIsNotRefusedWhileAnApiSubstituteAnswersIt(): void
    {
        $this->proxy->hasACodexLogin = false;
        $check = $this->proxy->check(MismatchedReviewProxy::tiersOn(Provider::Codex, Provider::Anthropic));

        $check->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS, Tier::Standard);

        self::assertNull($check->problem());
        self::assertSame([[], []], [$this->proxy->queued, $this->proxy->log->cleanLogs()]);
    }

    public function testACodexTierWithALoginStillWaitsBesideAnApiSubstitute(): void
    {
        self::assertInstanceOf(ReviewProxyUnavailable::class, $this->proxy->check(MismatchedReviewProxy::tiersOn(Provider::Codex, Provider::Anthropic))->problem());
    }

    public function testACodexTierWithoutALoginAndWithoutSubstitutesStillWaits(): void
    {
        $this->proxy->hasACodexLogin = false;

        self::assertInstanceOf(ReviewProxyUnavailable::class, $this->proxy->check(MismatchedReviewProxy::tiersOn(Provider::Codex))->problem());
    }

    public function testATierWhoseEveryProviderCoolsDownWaitsForTheImageItsCliNeedsThen(): void
    {
        $this->proxy->cooldowns->coolDown(new Account(Provider::ClaudeCode, Account::DEFAULT), 60);
        $this->proxy->cooldowns->coolDown(new Account(Provider::Anthropic, Account::DEFAULT), 30);

        self::assertInstanceOf(ReviewProxyUnavailable::class, $this->proxy->check(MismatchedReviewProxy::tiersOn(Provider::ClaudeCode, Provider::Anthropic))->problem());
    }

    /**
     * @return iterable<string, array{Provider}>
     */
    public static function subscriptionClis(): iterable
    {
        yield 'Claude Code' => [Provider::ClaudeCode];
        yield 'Codex' => [Provider::Codex];
    }

    #[DataProvider('subscriptionClis')]
    public function testAnApiTierWaitsWhileItsCliSubstituteIsTheOneThatAnswers(Provider $substitute): void
    {
        $this->proxy->cooldowns->coolDown(new Account(Provider::Anthropic, Account::DEFAULT), 60);
        $check = $this->proxy->check(MismatchedReviewProxy::tiersOn(Provider::Anthropic, $substitute));

        self::assertInstanceOf(ReviewProxyUnavailable::class, $check->problem());
        self::assertSame([[], [], []], [$this->proxy->queued, $this->proxy->engine->images->asked(), $this->proxy->log->cleanLogs()]);

        $this->expectException(ReviewProxyUnavailable::class);

        $check->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS, Tier::Standard);
    }

    #[DataProvider('subscriptionClis')]
    public function testAnApiTierThatAnswersItselfIsNotRefusedForItsCliSubstitute(Provider $substitute): void
    {
        $check = $this->proxy->check(MismatchedReviewProxy::tiersOn(Provider::Anthropic, $substitute));

        $check->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS, Tier::Standard);

        self::assertNull($check->problem());
        self::assertSame([], $this->proxy->queued);
    }

    public function testAnEngineThatDoesNotAnswerRefusesReviewsWithItsReasonAndNamesNoBuild(): void
    {
        $this->proxy->engine->goDown();

        $this->assertRefusedWithoutACommandFor('Connection refused');
    }

    public function testSourcesThatCannotBeReadRefuseReviewsAndNameNoBuild(): void
    {
        $this->proxy = new MismatchedReviewProxy(__DIR__.'/absent');

        $this->assertRefusedWithoutACommandFor('cannot be read');
    }

    protected function setUp(): void
    {
        $this->proxy = new MismatchedReviewProxy();
    }

    private function check(): ReviewProxyCheck
    {
        return $this->proxy->check();
    }

    // Both tiers are reachable, because a panel rule can add the reviewer on the CLI only to a larger change.
    private function checkOfAnApiAndACliTier(): ReviewProxyCheck
    {
        $this->proxy->reviewerTiers = [Tier::Standard, Tier::Strong];

        return $this->proxy->check(MismatchedReviewProxy::tiersOfAnApiAndACli());
    }

    private function refusal(): ?ReviewProxyUnavailable
    {
        try {
            $this->check()->requireReadyFor(MismatchedReviewProxy::PROJECT_IN_JOBS, Tier::Standard);
        } catch (ReviewProxyUnavailable $refusal) {
            return $refusal;
        }

        return null;
    }

    private function assertRefusedWithoutACommandFor(string $reason): void
    {
        $refusal = $this->refusal();

        self::assertInstanceOf(ReviewProxyUnavailable::class, $refusal);
        self::assertNull($refusal->command);
        self::assertStringContainsString($reason, $refusal->getMessage());
        self::assertSame([], $this->proxy->queued);
    }
}
