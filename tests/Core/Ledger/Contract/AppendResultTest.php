<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger\Contract;

use Intakt\Core\Ledger\Contract\AppendResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(AppendResult::class)]
final class AppendResultTest extends TestCase
{
    public function testAnAppendLockedOutByAnotherWriterFailsAndSaysSo(): void
    {
        $result = AppendResult::lockedOut('the event was not stored: a lock');

        self::assertSame([false, true, 'the event was not stored: a lock'], [$result->succeeded(), $result->wasLockedOut(), $result->failure]);
    }

    public function testAnOrdinaryFailureIsNotTakenForALock(): void
    {
        $result = AppendResult::failed('the event was not stored: a constraint');

        self::assertSame([false, false], [$result->succeeded(), $result->wasLockedOut()]);
    }

    public function testAStoredEventIsNeitherFailedNorLockedOut(): void
    {
        $result = AppendResult::appended(Uuid::v7());

        self::assertSame([true, false], [$result->succeeded(), $result->wasLockedOut()]);
    }
}
