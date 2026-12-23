<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Issue::class)]
final class IssueTest extends TestCase
{
    public function testAnIssueCreatedFromTheEndOnIsLeftOut(): void
    {
        $before = new Issue(1, new DateTimeImmutable('2026-11-09T23:59:59Z'), null, false);
        $after = new Issue(1, new DateTimeImmutable('2026-11-10T00:00:00Z'), null, false);

        self::assertSame([$before], Issue::before([$after, $before], new DateTimeImmutable('2026-11-10T00:00:00Z')));
    }

    public function testAnIssueClosedFromTheEndOnWasStillOpenThen(): void
    {
        $created = new DateTimeImmutable('2026-11-01T09:00:00Z');
        $closedBefore = new Issue(1, $created, new DateTimeImmutable('2026-11-09T23:59:59Z'), true);
        $closedAfter = new Issue(2, $created, new DateTimeImmutable('2026-11-10T00:00:00Z'), true);

        self::assertEquals(
            [$closedBefore, new Issue(2, $created, null, false)],
            Issue::before([$closedBefore, $closedAfter], new DateTimeImmutable('2026-11-10T00:00:00Z')),
        );
    }
}
