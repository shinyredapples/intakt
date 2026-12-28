<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartGuard;
use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use Intakt\Core\Lanes\Contract\ReviewLaneAdmission;
use Intakt\Core\Lanes\Contract\ReviewLaneQueue;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundStarts;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedTask;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeLabels;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\ClosedPullRequestStop;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Job\ReadyReviewProxy;
use Intakt\Tests\Core\Watcher\Infrastructure\DeployAdmission;
use Intakt\Tests\Core\Watcher\Infrastructure\StalledRounds;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// A second connection on the same database file, as another worker of an install, because only a real SQLite writer lock shows whether the title read waits inside the start transaction. On another database the test skips: only a file-backed SQLite has that lock.
#[Group('persistence')]
#[CoversClass(RoundStarts::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(WatchedProject::class)]
#[UsesClass(WatchedTask::class)]
final class RoundStartsOnSqliteTest extends KernelTestCase
{
    private const int SQLITE_BUSY = 5;

    public function testAWatchedTitleIsReadBeforeTheStartTakesTheSqliteWriteLock(): void
    {
        $container = self::getContainer();
        EmptyDatabase::rowsIn($container);
        $entities = $container->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);

        if (!$entities->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('Only SQLite takes one write lock for the whole database.');
        }

        $file = $entities->getConnection()->fetchAssociative('PRAGMA database_list')['file'] ?? null;
        self::assertIsString($file);
        self::assertNotSame('', $file);
        $peer = new PDO('sqlite:'.$file);
        $peer->exec('PRAGMA busy_timeout = 0');
        $peerWroteWhileReading = false;
        $texts = self::createStub(ChangeTexts::class);
        $texts->method('publishedOf')->willReturnCallback(static function () use ($peer, &$peerWroteWhileReading): ChangeText {
            try {
                $peer->exec('BEGIN IMMEDIATE');
                $peer->exec('ROLLBACK');
                $peerWroteWhileReading = true;
            } catch (PDOException $failure) {
                if (self::SQLITE_BUSY !== ($failure->errorInfo[1] ?? null)) {
                    throw $failure;
                }
            }

            return new ChangeText('fix: keep the watched title in the task', '');
        });
        $guard = self::createStub(StartGuard::class);
        $guard->method('decideRound')->willReturn(StartDecision::Start);
        $labels = self::createStub(ChangeLabels::class);
        $labels->method('steeringOf')->willReturn(new Labels());
        $rounds = $container->get(StartedRounds::class);
        self::assertInstanceOf(StartedRounds::class, $rounds);
        $open = RecordedForge::change('7', 'a', '2026-11-02T09:00:00Z');
        $project = new WatchedProject('alpha', new ChangeSource('repo', 'main'), 'Review it.', $texts, new TrustedAuthors());

        $lane = self::createStub(ReviewLaneAdmission::class);
        $lane->method('takeAdmitted')->willReturn(true);
        $lane->method('startWithCyclesLeft')->willReturnCallback(static fn (AdmittedReviewHead $admitted, Closure $start): mixed => $start());

        new RoundStarts(new RecordingCommandBus(), $rounds, new WatcherLedger(new InMemoryLedger()), $labels, $guard, $lane, self::createStub(ReviewLaneQueue::class), new ClosedPullRequestStop(self::createStub(PullRequestStates::class), new NullLogger()), new ReviewSlots($entities, new LockFactory(new InMemoryStore()), 10, new StalledRounds(), new DeployAdmission()), new ReadyReviewProxy())
            ->admittedAs(self::createStub(AdmittedReviewHead::class))
            ->startFor($project, new HeadDecision($open, HeadAdmission::Green), $project->taskAt($open));

        self::assertTrue($peerWroteWhileReading);
    }
}
