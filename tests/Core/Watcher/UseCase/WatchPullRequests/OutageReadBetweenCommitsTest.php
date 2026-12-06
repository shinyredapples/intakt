<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

// Two connections to one SQLite file, so the probe's commit lands between the poll's two reads as it would from another worker.
#[CoversClass(WatcherLedger::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(EventRecord::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[Group('persistence')]
final class OutageReadBetweenCommitsTest extends KernelTestCase
{
    private string $path;

    public function testAnEndAndANewerOutageCommittedBetweenThePollsTwoReadsLeaveTheNewerOutageOpen(): void
    {
        $writer = $this->manager(new Configuration());
        new SchemaTool($writer)->createSchema([$writer->getClassMetadata(EventRecord::class)]);
        $written = $this->ledger($writer);
        $old = $written->append(new LedgerEvent(LedgerEventKind::OutageBegan, '{}', 'round-1'))->id;
        self::assertInstanceOf(Uuid::class, $old);
        $newer = null;
        $reads = new Configuration();
        $reads->setMiddlewares([new Middleware(new BeforeTheSecondLedgerRead(static function () use ($writer, $written, $old, &$newer): void {
            $writer->getConnection()->transactional(static function () use ($written, $old, &$newer): void {
                self::assertTrue($written->append(new LedgerEvent(LedgerEventKind::OutageEnded, json_encode(['outage' => $old->toRfc4122()], JSON_THROW_ON_ERROR)))->succeeded());
                $newer = $written->append(new LedgerEvent(LedgerEventKind::OutageBegan, '{}', 'round-2'))->id;
            });
        }))]);

        $open = new WatcherLedger($this->ledger($this->manager($reads)))->openOutage();

        self::assertInstanceOf(Uuid::class, $newer);
        self::assertSame($newer->toRfc4122(), $open?->toRfc4122());
    }

    protected function setUp(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'outage-reads-');
        self::assertIsString($path);
        $this->path = $path;
    }

    protected function tearDown(): void
    {
        unlink($this->path);
        parent::tearDown();
    }

    private function manager(Configuration $configuration): EntityManager
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $default = $registry->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $default);

        return new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->path], $configuration), $default->getConfiguration());
    }

    private function ledger(EntityManager $manager): DoctrineLedger
    {
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);

        return new DoctrineLedger($registry, new MockClock('2026-12-06 12:00:00'));
    }
}
