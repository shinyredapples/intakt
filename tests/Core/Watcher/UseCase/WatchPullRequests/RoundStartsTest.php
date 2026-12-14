<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundStarts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedTask;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(RoundStarts::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(WatchedProject::class)]
#[UsesClass(WatchedTask::class)]
final class RoundStartsTest extends KernelTestCase
{
    public function testAHeadThatAlreadyHasItsRoundSettlesWithoutReadingTheTitleAgain(): void
    {
        $reads = 0;
        $texts = self::createStub(ChangeTexts::class);
        $texts->method('publishedOf')->willReturnCallback(static function () use (&$reads): ChangeText {
            return 1 === ++$reads ? new ChangeText('fix: keep the watched title in the task', '') : throw new ForgeReadFailed('The title is unavailable.');
        });
        $bus = new RecordingCommandBus();
        $starts = $this->roundStarts($bus);
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts, new TrustedAuthors());
        $decision = new HeadDecision($open, HeadAdmission::Green);

        $admitted = $starts->admittedAs(self::createStub(AdmittedReviewHead::class));
        $admitted->startFor($project, $decision, $project->taskAt($open));
        $admitted->startFor($project, $decision, $project->taskAt($open));

        self::assertSame(1, $reads);
        self::assertCount(1, $bus->started);
    }

    public function testAHeadTheLaneHasNotAdmittedStartsNoRoundAndReadsNoTitle(): void
    {
        $reads = 0;
        $texts = self::createStub(ChangeTexts::class);
        $texts->method('publishedOf')->willReturnCallback(static function () use (&$reads): ChangeText {
            ++$reads;

            return new ChangeText('fix: keep the watched title in the task', '');
        });
        $bus = new RecordingCommandBus();
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts, new TrustedAuthors());

        $this->roundStarts($bus)->startFor($project, new HeadDecision($open, HeadAdmission::Green), $project->taskAt($open));

        self::assertSame(0, $reads);
        self::assertSame([], $bus->started);
    }

    private function roundStarts(RecordingCommandBus $bus): RoundStarts
    {
        $container = self::getContainer();
        EmptyDatabase::rowsIn($container);
        $rounds = $container->get(StartedRounds::class);
        self::assertInstanceOf(StartedRounds::class, $rounds);
        $guard = self::createStub(StartGuard::class);
        $guard->method('decideRound')->willReturn(StartDecision::Start);
        $labels = self::createStub(ChangeLabels::class);
        $labels->method('steeringOf')->willReturn(new Labels());

        $lane = self::createStub(ReviewLaneAdmission::class);
        $lane->method('takeAdmitted')->willReturn(true);
        $lane->method('startWithCyclesLeft')->willReturnCallback(static fn (AdmittedReviewHead $admitted, Closure $start): mixed => $start());

        return new RoundStarts($bus, $rounds, new WatcherLedger(new InMemoryLedger()), $labels, $guard, $lane, self::createStub(ReviewLaneQueue::class));
    }
}
