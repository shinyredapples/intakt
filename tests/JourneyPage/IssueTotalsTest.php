<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IssueTotals::class)]
#[UsesClass(FigureSource::class)]
#[UsesClass(Issue::class)]
#[UsesClass(PageRegion::class)]
final class IssueTotalsTest extends TestCase
{
    public function testTheIssuesOpenedSinceTheFirstOneAreSplitIntoDoneDroppedAndOpen(): void
    {
        $closed = new DateTimeImmutable('2026-11-05T10:00:00Z');

        $region = $this->region([
            new Issue(null, new DateTimeImmutable('2026-10-28T09:00:00Z'), $closed, false),
            new Issue(null, new DateTimeImmutable('2026-10-27T09:00:00Z'), $closed, false),
            new Issue(null, new DateTimeImmutable('2026-10-29T09:00:00Z'), $closed, true),
            new Issue(null, new DateTimeImmutable('2026-11-13T09:00:00Z'), null, false),
        ]);

        self::assertSame('issue-totals', $region->name);
        self::assertSame(<<<'MD'
            From 2026-10-27 to 2026-11-13, the number of issues opened is 4 counted. By their state today, done: 2 counted, dropped: 1 counted, open: 1 counted.

            Counted: from the issues the GitHub API lists, without those closed as a duplicate.
            MD, $region->text);
    }

    public function testAReopenedIssueOnceDroppedCountsAsOpenOnly(): void
    {
        $region = $this->region([new Issue(null, new DateTimeImmutable('2026-10-27T09:00:00Z'), null, true)]);

        self::assertStringContainsString('the number of issues opened is 1 counted. By their state today, done: 0 counted, dropped: 0 counted, open: 1 counted.', $region->text);
    }

    public function testWithoutAnyIssueNoFigureIsClaimed(): void
    {
        self::assertSame('No issue is recorded yet.', $this->region([])->text);
    }

    /**
     * @param list<Issue> $issues
     */
    private function region(array $issues): PageRegion
    {
        return new IssueTotals(new DateTimeImmutable('2026-11-13T10:00:00Z'))->region($issues);
    }
}
