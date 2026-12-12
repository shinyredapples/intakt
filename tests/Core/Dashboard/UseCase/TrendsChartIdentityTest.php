<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

// A pushed Trends part is morphed, and a morph matches elements by id, so each reviewer's figure carries an id of its role, percent-encoded so two roles never share one: a push that adds a reviewer before it keeps focus and the tip on the same reviewer's bars (#3160).
#[CoversNothing]
final class TrendsChartIdentityTest extends KernelTestCase
{
    private const string PARTIAL = 'dashboard/_trends_figures.html.twig';

    public function testEachReviewersFigureIsNamedByItsRoleNotItsPosition(): void
    {
        self::assertSame(['reviewer-catches-security'], $this->figureIds([$this->reviewer('security')]));
        self::assertSame(['reviewer-catches-correctness', 'reviewer-catches-security'], $this->figureIds([$this->reviewer('correctness'), $this->reviewer('security')]));
    }

    public function testARoleWithASpaceGivesAnIdWithoutOne(): void
    {
        self::assertSame(['reviewer-catches-Code%20style'], $this->figureIds([$this->reviewer('Code style')]));
    }

    public function testRolesThatDifferOnlyInCaseOrPunctuationGetDistinctIds(): void
    {
        $ids = $this->figureIds([$this->reviewer('Code style'), $this->reviewer('code-style'), $this->reviewer("o'brien two"), $this->reviewer('o-brien--two')]);

        self::assertSame(['reviewer-catches-Code%20style', 'reviewer-catches-code-style', 'reviewer-catches-o%27brien%20two', 'reviewer-catches-o-brien--two'], $ids);
        self::assertSame($ids, array_values(array_unique($ids)));
    }

    public function testARoleNamedTitleDoesNotTakeTheHeadingsId(): void
    {
        $ids = $this->page([$this->reviewer('title')])->filter('[id]')->each(static fn (Crawler $element): string => (string) $element->attr('id'));

        self::assertSame($ids, array_values(array_unique($ids)));
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewer(string $role): array
    {
        return ['role' => $role, 'bars' => [['label' => 'P1', 'value' => 1, 'part' => 1, 'inWords' => 'One', 'reading' => '1 P1 finding', 'detail' => 'Found alone']]];
    }

    /**
     * @param list<array<string, mixed>> $reviewers
     *
     * @return list<string|null>
     */
    private function figureIds(array $reviewers): array
    {
        return $this->page($reviewers)->filter('#chart-catches figure')->each(static fn (Crawler $figure): ?string => $figure->attr('id'));
    }

    /**
     * @param list<array<string, mixed>> $reviewers
     */
    private function page(array $reviewers): Crawler
    {
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);
        $trends = [
            'demoLeftOut' => false, 'canLeaveOutTheDemo' => false, 'anyReview' => true,
            'roundsRun' => 1, 'costPerRound' => null, 'caughtByOneReviewerOnlyPercent' => null,
            'seriousActFindings' => null, 'medianTimeToVerdict' => null,
            'reviewerCatches' => ['reviewers' => $reviewers, 'takeaway' => '', 'scaleTop' => 2],
            'findingDispositionCounts' => null, 'reviewsPerDay' => null,
        ];

        return new Crawler($twig->render(self::PARTIAL, ['trends' => $trends, 'bench' => null, 'sample_can_start' => false]));
    }
}
