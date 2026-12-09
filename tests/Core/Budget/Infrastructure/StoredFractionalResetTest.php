<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Infrastructure\AccountReadingLock;
use Intakt\Core\Budget\Infrastructure\DoctrineMeasuredUse;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(CeilingStartGuard::class)]
#[UsesClass(DoctrineMeasuredUse::class)]
#[UsesClass(AccountReadingLock::class)]
final class StoredFractionalResetTest extends KernelTestCase
{
    public function testAnInferredResetEndsAtTheSameSecondBeforeAndAfterTheReadingIsReloaded(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        new SchemaTool($entities)->createSchema($entities->getMetadataFactory()->getAllMetadata());
        $clock = new MockClock('2026-11-02 08:00:00.500000 UTC');
        $account = new Account(Provider::ClaudeCode, 'fractional');
        $store = new DoctrineMeasuredUse($entities, $clock, new EventDispatcher(), new AccountReadingLock(new LockFactory(new InMemoryStore())));
        $guard = new CeilingStartGuard($store, $clock, ['five-hour' => 60.0, 'weekly' => 70.0]);
        $store->record(new WindowReading($account, UsageWindow::Weekly, new Usage(75.0, new DateTimeImmutable('2026-11-02 13:00:00 UTC'))));
        $store->record(new WindowReading($account, UsageWindow::FiveHour, new Usage(65.0, null)));

        $room = $guard->roomOf($account);
        $clock->sleep(17999.5);
        $decided = $guard->decide($account, 0);
        $entities->clear();
        $reloaded = $guard->decide($account, 0);

        self::assertSame(
            [UsageWindow::Weekly, '13:00:00', $reloaded],
            [$room->atCeiling, $room->resetsAt?->format('H:i:s'), $decided],
        );
    }
}
