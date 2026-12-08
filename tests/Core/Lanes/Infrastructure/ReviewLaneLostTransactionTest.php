<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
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
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordingCommandBus;
use Intakt\Tests\Support\KernelTestCase;
use PDO;
use PgSql\Connection as PgSqlConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Throwable;

#[Group('persistence')]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(ReviewLaneChoice::class)]
#[UsesClass(AdmittedHeadTakenOutsideRoundTransaction::class)]
#[UsesClass(StartedRounds::class)]
final class ReviewLaneLostTransactionTest extends KernelTestCase
{
    public function testTheHeadSurvivesWhenTheRoundTransactionEndsBeforeTheTake(): void
    {
        $container = self::getContainer();
        EmptyDatabase::in($container);
        $manager = $container->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $heads = new ReviewLaneHeads($manager);
        $change = RecordedForge::change('7', 'b', '2026-12-06T09:00:00Z');
        $heads->queue(new PushedHead('demo', new ChangeId('7'), new CommitId($change->head->hash)), $clock->now());
        $head = $heads->queued('demo', $change->id);
        self::assertInstanceOf(ReviewLaneHead::class, $head);
        $look = $heads->startLook($head);
        self::assertNotNull($look);
        $heads->recordFinished($head, $clock->now(), $look);
        $choice = new ReviewLaneChoice([new LookedHead($head, HeadLook::Finished)], [], []);
        [$admitted] = $heads->admitAllForReview($choice, $clock->now());
        $rounds = new StartedRounds($manager, new PendingHeads($manager, $clock), new DiscardedRounds(new RecordingCommandBus(), new NullLogger()));
        $native = $manager->getConnection()->getNativeConnection();
        if (!$native instanceof PDO) {
            self::markTestSkipped('The fixture rolls back through PDO.');
        }

        $failure = null;
        try {
            $rounds->startOnce('demo', $change, function () use ($native, $heads, $admitted): QueuedRound {
                $native->rollBack();

                return $heads->takeAdmitted($admitted) ? RecordingCommandBus::queued(1) : throw new RuntimeException('Admission was refused.');
            });
        } catch (Throwable $caught) {
            $failure = $caught;
        }

        self::assertNotNull($failure);
        self::assertSame(0, $manager->getRepository(StartedRound::class)->count([]));
        self::assertNotNull($heads->queued('demo', $change->id));
    }

    public function testTheTakeIsRefusedWhenTheDriverCannotConfirmATransaction(): void
    {
        $container = self::getContainer();
        EmptyDatabase::in($container);
        $manager = $container->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $at = new MockClock('2026-12-06 10:00:00 UTC')->now();
        $id = new ChangeId('7');
        $heads = new ReviewLaneHeads($manager);
        $heads->queue(new PushedHead('demo', $id, new CommitId(str_repeat('b', 40))), $at);
        $queued = $heads->queued('demo', $id);
        self::assertInstanceOf(ReviewLaneHead::class, $queued);
        $looked = new LookedHead($queued, HeadLook::Pending);

        $parameters = $manager->getConnection()->getParams();
        $parameters['wrapperClass'] = UnaskableNativeConnection::class;
        $connection = DriverManager::getConnection($parameters);
        $other = self::createStub(EntityManagerInterface::class);
        $other->method('getConnection')->willReturn($connection);
        $connection->beginTransaction();
        self::assertTrue($connection->isTransactionActive());

        $this->expectException(AdmittedHeadTakenOutsideRoundTransaction::class);

        try {
            (void) new ReviewLaneHeads($other)->takeAdmitted($looked);
        } finally {
            self::assertNotNull($heads->queued('demo', $id));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function drivers(): iterable
    {
        yield 'PDO' => ['pdo'];

        // Because every PostgreSQL URL maps to pdo_pgsql and a skipped row fails the tests gate, the native row is listed only where it can run.
        if (extension_loaded('pgsql') && str_starts_with((string) ($_SERVER['DATABASE_URL'] ?? ''), 'postgres')) {
            yield 'native PostgreSQL' => ['pgsql'];
        }
    }

    #[DataProvider('drivers')]
    public function testARollbackBehindTheConnectionWrapperRefusesTheTakeAndARoundTransactionTakesTheHeadLater(string $driver): void
    {
        $container = self::getContainer();
        EmptyDatabase::in($container);
        $manager = $container->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        if ('pgsql' === $driver) {
            $wrapper = $manager->getConnection();
            $manager = new EntityManager(DriverManager::getConnection(['driver' => 'pgsql', ...array_diff_key($wrapper->getParams(), ['driver' => true, 'driverClass' => true])], $wrapper->getConfiguration()), $manager->getConfiguration());
        }

        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $heads = new ReviewLaneHeads($manager);
        $change = RecordedForge::change('7', 'b', '2026-12-06T09:00:00Z');
        $heads->queue(new PushedHead('demo', new ChangeId('7'), new CommitId($change->head->hash)), $clock->now());
        $head = $heads->queued('demo', $change->id);
        self::assertInstanceOf(ReviewLaneHead::class, $head);
        $look = $heads->startLook($head);
        self::assertNotNull($look);
        $heads->recordFinished($head, $clock->now(), $look);
        [$admitted] = $heads->admitAllForReview(new ReviewLaneChoice([new LookedHead($head, HeadLook::Finished)], [], []), $clock->now());
        $rounds = new StartedRounds($manager, new PendingHeads($manager, $clock), new DiscardedRounds(new RecordingCommandBus(), new NullLogger()));
        $native = $manager->getConnection()->getNativeConnection();
        self::assertSame($driver, match (true) {
            $native instanceof PDO => 'pdo',
            $native instanceof PgSqlConnection => 'pgsql',
            default => $native::class,
        });

        $refused = null;
        try {
            $rounds->startOnce('demo', $change, static function () use ($native, $heads, $admitted): QueuedRound {
                if ($native instanceof PDO) {
                    $native->rollBack();
                } elseif ($native instanceof PgSqlConnection) {
                    pg_query($native, 'ROLLBACK');
                }

                return $heads->takeAdmitted($admitted) ? RecordingCommandBus::queued(1) : throw new RuntimeException('Admission was refused.');
            });
        } catch (AdmittedHeadTakenOutsideRoundTransaction $caught) {
            $refused = $caught;
        }

        self::assertNotNull($refused);
        self::assertNotNull($heads->queued('demo', $change->id));
        self::assertSame(0, $manager->getRepository(StartedRound::class)->count([]));

        $rounds->startOnce('demo', $change, static fn (): QueuedRound => $heads->takeAdmitted($admitted) ? RecordingCommandBus::queued(1) : throw new RuntimeException('Admission was refused.'));

        self::assertNull($heads->queued('demo', $change->id));
        self::assertSame(1, $manager->getRepository(StartedRound::class)->count([]));
    }
}
