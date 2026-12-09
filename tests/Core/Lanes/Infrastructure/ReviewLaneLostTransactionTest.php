<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\AdmittedHeadTakenOutsideRoundTransaction;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\RoundTransactionLost;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PDO;
use PgSql\Connection as PgSqlConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(AdmittedHead::class)]
#[UsesClass(AdmittedHeadTakenOutsideRoundTransaction::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(ReviewLaneChoice::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(RoundTransactionLost::class)]
#[UsesClass(StartedRound::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(DiscardedRounds::class)]
#[UsesClass(QueuedRound::class)]
#[Group('persistence')]
final class ReviewLaneLostTransactionTest extends KernelTestCase
{
    private MockClock $clock;

    public function testTheTakeIsRefusedWhenPdoEndedTheTransactionThatDoctrineStillCountsAsOpen(): void
    {
        $heads = new ReviewLaneHeads($this->manager());
        $admitted = $this->admitted($heads);
        $native = $this->pdo();
        $rounds = new StartedRounds($this->manager(), new PendingHeads($this->manager(), $this->clock), new DiscardedRounds(new RecordingCommandBus(), new NullLogger()));

        try {
            $rounds->takingAfterStart(static function () use ($heads, $admitted): void {
                if (!$heads->takeAdmitted($admitted)) {
                    throw new LogicException('The take matched no head.');
                }
            })->startOnce('demo', $this->change(), static function () use ($native): QueuedRound {
                $native->rollBack();

                return RecordingCommandBus::queued(1);
            });
            self::fail('Expected the start to notice the lost transaction.');
        } catch (RoundTransactionLost) {
        }

        self::assertSame([0, true], [$this->manager()->getRepository(StartedRound::class)->count([]), $heads->queued('demo', new ChangeId('7')) instanceof ReviewLaneHead]);
    }

    public function testTheHeadStaysDueWhenTheStartCommitsPastDoctrineBeforeTheTake(): void
    {
        $heads = new ReviewLaneHeads($this->manager());
        $admitted = $this->admitted($heads);
        $native = $this->pdo();
        $rounds = new StartedRounds($this->manager(), new PendingHeads($this->manager(), $this->clock), new DiscardedRounds(new RecordingCommandBus(), new NullLogger()));

        try {
            $rounds->takingAfterStart(static function () use ($heads, $admitted): void {
                if (!$heads->takeAdmitted($admitted)) {
                    throw new LogicException('The take matched no head.');
                }
            })->startOnce('demo', $this->change(), static function () use ($native): QueuedRound {
                $native->commit();

                return RecordingCommandBus::queued(1);
            });
            self::fail('Expected the start to notice the lost transaction.');
        } catch (RoundTransactionLost) {
        }

        self::assertSame([0, true], [$this->manager()->getRepository(StartedRound::class)->count([]), $heads->queued('demo', new ChangeId('7')) instanceof ReviewLaneHead]);
    }

    public function testTheHeadStaysQueuedWhileItsStaleRoundStillOwesItsQueuedLine(): void
    {
        $rounds = new StartedRounds($this->manager(), new PendingHeads($this->manager(), $this->clock), new DiscardedRounds(new RecordingCommandBus(), new NullLogger()));
        $rounds->startOnce('demo', $this->change(), static fn (): QueuedRound => RecordingCommandBus::queued(1));
        $rounds->markStaleOnce($rounds->roundAt('demo', $this->change()) ?? throw new LogicException('The round was stored.'), static function (StartedRound $round): void {});
        $heads = new ReviewLaneHeads($this->manager());
        $admitted = $this->admitted($heads);
        $started = false;

        $rounds->takingAfterStart(static function () use ($heads, $admitted): void {
            if (!$heads->takeAdmitted($admitted)) {
                throw new LogicException('The take matched no head.');
            }
        })->startOnce('demo', $this->change(), static function () use (&$started): QueuedRound {
            $started = true;

            return RecordingCommandBus::queued(2);
        });

        self::assertSame([false, true], [$started, $heads->queued('demo', new ChangeId('7')) instanceof ReviewLaneHead]);
    }

    public function testTheTakeIsRefusedWhenTheDriverCannotConfirmATransaction(): void
    {
        $admitted = $this->admitted(new ReviewLaneHeads($this->manager()));
        $connection = DriverManager::getConnection($this->manager()->getConnection()->getParams(), new Configuration()->setMiddlewares([$this->unaskableDriver()]));
        $heads = new ReviewLaneHeads(new EntityManager($connection, $this->manager()->getConfiguration()));

        try {
            $connection->transactional(static fn (): bool => $heads->takeAdmitted($admitted));
            self::fail('Expected the take to be refused.');
        } catch (AdmittedHeadTakenOutsideRoundTransaction) {
            // Swallowed because the refusal is the behavior under test; the assert below checks what it leaves behind.
        }

        self::assertInstanceOf(ReviewLaneHead::class, $heads->queued('demo', new ChangeId('7')));
    }

    public function testTheTakeIsRefusedOutsideAnyTransaction(): void
    {
        $heads = new ReviewLaneHeads($this->manager());
        $admitted = $this->admitted($heads);

        $this->expectException(AdmittedHeadTakenOutsideRoundTransaction::class);

        (void) $heads->takeAdmitted($admitted);
    }

    public function testARollbackBehindDbalLeavesTheHeadQueuedUntilTheRoundRetryCommits(): void
    {
        $connection = $this->manager()->getConnection();
        $heads = new ReviewLaneHeads($this->manager());
        $admitted = $this->admitted($heads);
        $connection->beginTransaction();
        $native = $connection->getNativeConnection();
        $rolledBack = match (true) {
            $native instanceof PDO => $native->rollBack(),
            $native instanceof PgSqlConnection => false !== pg_query($native, 'ROLLBACK'),
            default => self::fail(sprintf('Cannot end a transaction behind DBAL through the native connection of the driver %s.', $connection->getDriver()::class)),
        };
        self::assertSame([true, true], [$rolledBack, $connection->isTransactionActive()]);

        try {
            (void) $heads->takeAdmitted($admitted);
            self::fail('Expected the take to be refused.');
        } catch (AdmittedHeadTakenOutsideRoundTransaction) {
            // Swallowed because the refusal is the behavior under test; the asserts below check what it leaves behind.
        } finally {
            // Closed because DBAL still counts the transaction the server already ended, and only a reconnect forgets it.
            $connection->close();
        }

        self::assertSame([0, true], [$this->roundCount(), $heads->queued('demo', new ChangeId('7')) instanceof ReviewLaneHead]);

        new StartedRounds($this->manager(), new PendingHeads($this->manager(), $this->clock), new DiscardedRounds(new RecordingCommandBus(), new NullLogger()))
            ->takingAfterStart(static function () use ($heads, $admitted): void {
                if (!$heads->takeAdmitted($admitted)) {
                    throw new LogicException('The take matched no head.');
                }
            })->startOnce('demo', $this->change(), static fn (): QueuedRound => RecordingCommandBus::queued(1));

        self::assertSame([1, null], [$this->roundCount(), $heads->queued('demo', new ChangeId('7'))]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function admitted(ReviewLaneHeads $heads): AdmittedHead
    {
        $heads->queue(new PushedHead('demo', new ChangeId('7'), $this->change()->head), $this->clock->now());
        $head = $heads->queued('demo', new ChangeId('7')) ?? throw new LogicException('The head was queued.');
        $heads->recordFinished($head, $this->clock->now(), (int) $heads->startLook($head));
        [$admitted] = $heads->chooseAllForReview(new ReviewLaneChoice([new LookedHead($head, HeadLook::Finished)], [], []), $this->clock->now());

        return $admitted;
    }

    private function pdo(): PDO
    {
        $native = $this->manager()->getConnection()->getNativeConnection();
        if (!$native instanceof PDO) {
            self::markTestSkipped('Ends the transaction through PDO, which the configured driver does not use.');
        }

        return $native;
    }

    private function change(): OpenChange
    {
        return new OpenChange(new ChangeId('7'), new CommitId(str_repeat('b', 40)), new DateTimeImmutable('2026-12-06T09:00:00Z'));
    }

    private function unaskableDriver(): Middleware
    {
        return new class implements Middleware {
            public function wrap(Driver $driver): Driver
            {
                return new class($driver) extends AbstractDriverMiddleware {
                    public function connect(#[SensitiveParameter] array $params): Connection
                    {
                        return new UnaskableNativeConnection(parent::connect($params));
                    }
                };
            }
        };
    }

    private function roundCount(): int
    {
        return $this->manager()->getRepository(StartedRound::class)->count([]);
    }
}
