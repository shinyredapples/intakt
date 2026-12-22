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
            From 2026-10-27 to 2026-11-13, 4 counted issues were opened: 2 counted are done, 1 counted dropped and 1 counted open.

            Counted: from the issues the GitHub API lists.
            MD, $region->text);
    }

    public function testAReopenedIssueOnceDroppedCountsAsOpenOnly(): void
    {
        $region = $this->region([new Issue(null, new DateTimeImmutable('2026-10-27T09:00:00Z'), null, true)]);

        self::assertStringContainsString('1 counted issues were opened: 0 counted are done, 0 counted dropped and 1 counted open.', $region->text);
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
