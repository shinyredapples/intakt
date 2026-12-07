<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildsOnExpiringRoom;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(BuildSlots::class)]
#[UsesClass(Branch::class)]
#[UsesClass(BuildsOnExpiringRoom::class)]
final class BuildSlotsExpiringRoomTest extends KernelTestCase
{
    // The release before this one frees a slot without knowing the mark, so after a roll back and forward a free slot may still carry it.
    public function testAClaimOfASlotFreedWithoutClearingTheMarkIsNotChargedToTheRoom(): void
    {
        $slots = new BuildSlots($this->connection());
        $slots->open(1);
        $this->connection()->executeStatement('UPDATE build_slot SET on_expiring_room = 1 WHERE number = 1');

        $slots->claim(1, Branch::of('demo', 7, null), 7);

        self::assertSame(0, $slots->onExpiringRoom()->inThePool());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
