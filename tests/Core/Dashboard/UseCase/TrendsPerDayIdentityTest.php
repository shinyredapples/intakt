<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReviewsPerDay;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundStart;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

// A pushed Trends part is morphed, and a morph matches elements by id, so each per-day bar carries an id of its chart and its date: when a day is added or the oldest drops out, focus and the tip stay on the same day (#3160).
#[CoversNothing]
final class TrendsPerDayIdentityTest extends KernelTestCase
{
    private const string PARTIAL = 'dashboard/_trends_figures.html.twig';

    public function testEachPerDayBarIsNamedByItsChartAndDate(): void
    {
        self::assertSame(
            ['chart-per-day-passes-2026-10-27', 'chart-per-day-passes-2026-10-28', 'chart-per-day-passes-2026-10-29', 'chart-per-day-cost-2026-10-27', 'chart-per-day-cost-2026-10-28', 'chart-per-day-cost-2026-10-29'],
            $this->barIds($this->page(['2026-10-27', '2026-10-28', '2026-10-29'])),
        );
    }

    public function testADayKeepsItsIdWhenAnEarlierDayIsAdded(): void
    {
        $without = $this->barIds($this->page(['2026-10-27', '2026-10-28', '2026-10-29']));
        $with = $this->barIds($this->page(['2026-10-26', '2026-10-27', '2026-10-28', '2026-10-29']));

        self::assertSame($without, array_values(array_intersect($with, $without)));
        self::assertSame(['chart-per-day-passes-2026-10-26', 'chart-per-day-cost-2026-10-26'], array_values(array_diff($with, $without)));
    }

    public function testEveryIdOnThePartIsUnique(): void
    {
        $ids = $this->page(['2026-10-26', '2026-10-27', '2026-10-28'])->filter('[id]')->each(static fn (Crawler $element): string => (string) $element->attr('id'));

        self::assertSame($ids, array_values(array_unique($ids)));
    }

    // trends-per-day-push.browser.mjs pushes these files with the pinned Turbo, so they must stay what the whole part renders.
    public function testTheBrowserChecksFilesAreThePartOfThreeAndOfFourDays(): void
    {
        self::assertSame($this->browserFixture('three-days.html'), $this->page(['2026-10-27', '2026-10-28', '2026-10-29'])->filter('#trends-with-demo')->outerHtml());
        self::assertSame($this->browserFixture('four-days.html'), $this->page(['2026-10-26', '2026-10-27', '2026-10-28', '2026-10-29'])->filter('#trends-with-demo')->outerHtml());
    }

    private function browserFixture(string $name): string
    {
        $contents = file_get_contents(__DIR__.'/trends-per-day-push/'.$name);
        self::assertIsString($contents);

        return rtrim($contents, "\n");
    }

    /**
     * @param list<string> $days
     */
    private function page(array $days): Crawler
    {
        $rounds = array_map(fn (string $day): ReviewedRound => $this->priced('r-'.$day, $day.'T10:00:00+00:00'), $days);
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);
        $trends = [
            'demoLeftOut' => false, 'canLeaveOutTheDemo' => false, 'anyReview' => true,
            'roundsRun' => count($days), 'costPerRound' => null, 'caughtByOneReviewerOnlyPercent' => null,
            'seriousActFindings' => null, 'medianTimeToVerdict' => null,
            'reviewerCatches' => null, 'findingDispositionCounts' => null,
            'reviewsPerDay' => ReviewsPerDay::of($rounds) ?? throw new LogicException('Expected a per-day chart.'),
        ];

        return new Crawler($twig->render(self::PARTIAL, ['trends' => $trends, 'bench' => null, 'sample_can_start' => false]));
    }

    /**
     * @return list<string|null>
     */
    private function barIds(Crawler $page): array
    {
        return $page->filter('#chart-per-day rect.c-hit')->each(static fn (Crawler $bar): ?string => $bar->attr('id'));
    }

    private function priced(string $round, string $at): ReviewedRound
    {
        $moment = DateTimeImmutable::createFromFormat(DATE_ATOM, $at, new DateTimeZone('UTC'));

        if (false === $moment) {
            throw new LogicException('Not a time: '.$at);
        }

        return new ReviewedRound(new RoundStart($round, 'alpha', 2), new RoundPlace('feat/thing', 7), $moment, null)
            ->withTokens(new TokenFigures(100, 0, 0, 0, 20))
            ->withCost(Cost::inUsd(0.01, '2026-11-13'));
    }
}
