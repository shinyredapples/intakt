<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ThisWeek::class)]
#[CoversClass(ForgeText::class)]
#[CoversClass(Milestone::class)]
#[UsesClass(Moments::class)]
#[UsesClass(JourneyDates::class)]
#[UsesClass(FigureSource::class)]
#[UsesClass(Issue::class)]
#[UsesClass(PageRegion::class)]
#[UsesClass(PullRequest::class)]
final class ThisWeekTest extends TestCase
{
    public function testTheLineCountsTheWeekSinceMondayAndTheWholeWeekBefore(): void
    {
        $issues = [
            $this->issue('2026-11-08T23:59:59Z', '2026-11-09T00:00:00Z'),
            $this->issue('2026-11-09T00:00:00Z', null),
            $this->issue('2026-11-11T09:00:00Z', null),
        ];

        $region = $this->thisWeek([])->region($this->merged('2026-11-01T23:59:59Z', '2026-11-02T00:00:00Z', '2026-11-08T23:59:59Z', '2026-11-09T00:00:00Z'), $issues);

        self::assertSame('this-week', $region->name);
        self::assertSame(<<<'MD'
            **Where we are this week** (from Monday 2026-11-09 to 2026-11-13): pull requests merged: 1 counted (in the whole week before: 2 counted); issues opened: 2 counted; issues closed, done or dropped: 1 counted; issues open now: 2 counted.

            Counted: from the pull requests, issues and milestones the GitHub API lists, in weeks that start on Monday (UTC).
            MD, $region->text);
    }

    public function testOnASundayTheWeekStillStartsOnTheMondayBefore(): void
    {
        $region = new ThisWeek(new DateTimeImmutable('2026-11-15T23:59:59Z'), [])->region($this->merged(), []);

        self::assertStringContainsString('(from Monday 2026-11-09 to 2026-11-15)', $region->text);
    }

    public function testTheMilestoneIsTheFirstByDueDateThatHasAnOpenIssue(): void
    {
        $milestones = [
            new Milestone(4, 'No due date', 'g', null),
            new Milestone(3, 'Later', 'g', new DateTimeImmutable('2026-12-14T08:00:00Z')),
            new Milestone(2, 'Now', 'g', new DateTimeImmutable('2026-11-21T08:00:00Z')),
            new Milestone(1, 'Finished', 'g', new DateTimeImmutable('2026-10-27T08:00:00Z')),
        ];
        $issues = [
            $this->issue('2026-10-26T09:00:00Z', '2026-10-27T09:00:00Z', 1),
            $this->issue('2026-10-26T09:00:00Z', '2026-10-27T09:00:00Z', 2),
            $this->issue('2026-10-26T09:00:00Z', null, 2),
            $this->issue('2026-10-26T09:00:00Z', null, 3),
            $this->issue('2026-10-26T09:00:00Z', null, 4),
        ];

        $text = $this->thisWeek($milestones)->region($this->merged(), $issues)->text;

        self::assertStringContainsString(' The first milestone by due date with an open issue is Now: 1 counted done, 1 counted open.', $text);
    }

    public function testAMilestoneTitleIsWrittenAsLiteralText(): void
    {
        $text = $this->thisWeek([new Milestone(1, '<!-- journey:end this-week --> [x](y)', 'g', null)])->region($this->merged(), [$this->issue('2026-10-26T09:00:00Z', null, 1)])->text;

        self::assertStringContainsString('is &lt;\!\-\- journey\:end this\-week \-\-\> \[x\]\(y\): ', $text);
    }

    /**
     * @param list<Milestone> $milestones
     */
    private function thisWeek(array $milestones): ThisWeek
    {
        return new ThisWeek(new DateTimeImmutable('2026-11-13T10:00:00Z'), $milestones);
    }

    private function merged(string ...$moments): Moments
    {
        return Moments::ofMerges(array_map(static fn (string $moment): PullRequest => new PullRequest(new DateTimeImmutable($moment)), array_values($moments)));
    }

    private function issue(string $created, ?string $closed, ?int $milestone = null): Issue
    {
        return new Issue($milestone, new DateTimeImmutable($created), null === $closed ? null : new DateTimeImmutable($closed), false);
    }
}
