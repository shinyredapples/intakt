<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

// A pushed Trends part is morphed, and a morph matches elements by id, so each reviewer's figure carries an id of its role: a push that adds a reviewer before it keeps focus and the tip on the same reviewer's bars (#3160).
#[CoversNothing]
final class TrendsChartIdentityTest extends KernelTestCase
{
    private const string PARTIAL = 'dashboard/_trends_figures.html.twig';

    public function testEachReviewersFigureIsNamedByItsRoleNotItsPosition(): void
    {
        self::assertSame(['chart-catches-security'], $this->figureIds([$this->reviewer('security')]));
        self::assertSame(['chart-catches-correctness', 'chart-catches-security'], $this->figureIds([$this->reviewer('correctness'), $this->reviewer('security')]));
    }

    public function testARoleWithASpaceGivesAnIdWithoutOne(): void
    {
        self::assertSame(['chart-catches-code-style'], $this->figureIds([$this->reviewer('Code style')]));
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
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);
        $trends = [
            'demoLeftOut' => false, 'canLeaveOutTheDemo' => false, 'anyReview' => true,
            'roundsRun' => 1, 'costPerRound' => null, 'caughtByOneReviewerOnlyPercent' => null,
            'seriousActFindings' => null, 'medianTimeToVerdict' => null,
            'reviewerCatches' => ['reviewers' => $reviewers, 'takeaway' => '', 'scaleTop' => 2],
            'judgeOutcomes' => null, 'reviewsPerDay' => null,
        ];
        $page = new Crawler($twig->render(self::PARTIAL, ['trends' => $trends, 'bench' => null, 'sample_can_start' => false]));

        return $page->filter('#chart-catches figure')->each(static fn (Crawler $figure): ?string => $figure->attr('id'));
    }
}
