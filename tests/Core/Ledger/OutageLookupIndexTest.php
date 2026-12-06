<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Doctrine\DBAL\Connection;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

// The container's own connection and schema, so the plan is the one the resume poll gets on the installed database rather than on a schema built only for the test.
#[CoversClass(EventRecord::class)]
#[UsesClass(LedgerEventKind::class)]
final class OutageLookupIndexTest extends KernelTestCase
{
    public function testTheNewestOutageLookupOnTheApplicationDatabaseStopsAtTheFirstMatchWithoutSortingTheHistory(): void
    {
        $container = self::getContainer();
        new RoundFixture($container)->start(1);
        $connection = $container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        $plan = json_encode($connection->fetchAllAssociative('EXPLAIN QUERY PLAN SELECT position, kind, payload FROM ledger_event WHERE kind IN (?) ORDER BY position DESC LIMIT 1', [LedgerEventKind::OutageBegan->value]), JSON_THROW_ON_ERROR);

        self::assertStringContainsString('ledger_event_kind_position', $plan);
        self::assertStringNotContainsString('TEMP B-TREE', $plan);
    }
}
