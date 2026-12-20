<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

// Read from the mapping, because SQLite stores a longer kind without complaint and only another engine refuses it.
#[CoversClass(LedgerEventKind::class)]
#[UsesClass(EventRecord::class)]
final class EventKindColumnTest extends KernelTestCase
{
    public function testEveryLedgerEventKindFitsTheEventKindColumn(): void
    {
        $length = self::getContainer()->get(EntityManagerInterface::class)->getClassMetadata(EventRecord::class)->getFieldMapping('kind')->length;
        self::assertIsInt($length);

        $tooLong = array_values(array_filter(array_map(static fn (LedgerEventKind $kind): string => $kind->value, LedgerEventKind::cases()), static fn (string $kind): bool => strlen($kind) > $length));

        self::assertSame([], $tooLong);
    }
}
