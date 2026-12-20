<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Infrastructure\DemoTour;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\UseCase\CreateDemoProject\CreateDemoProjectCommand;
use Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

// Each load on a worker of its own, booted after the variable is set, because the tour reads INTAKT_COMPOSE_SERVICE when its service is built; the board itself reads the reviews it shows, so the tour's cost is what switching it on adds (#5329).
#[CoversClass(DemoTour::class)]
#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(LedgerRounds::class)]
#[CoversClass(ShowBoardController::class)]
final class BoardDemoTourTest extends DashboardPageTestCase
{
    private const string VARIABLE = 'INTAKT_COMPOSE_SERVICE';

    private const int UNRELATED_REVIEWS = 855;

    /** @var array{server: mixed, env: mixed} */
    private array $saved = ['server' => null, 'env' => null];

    private int $statusReads = 0;

    public function testSwitchingTheTourOnAddsNoWholeLedgerReadAndNoCallPerUnrelatedRound(): void
    {
        $this->givenUnrelatedReviews();

        $off = $this->costOfTheBoardWithTheTour('');
        $on = $this->costOfTheBoardWithTheTour('intakt');

        self::assertSame($off, $on);
    }

    public function testWithoutADemoRunTheBoardHoldsOnlyTheHiddenCaptionTarget(): void
    {
        $this->givenUnrelatedReviews();

        $caption = $this->boardWithTheTour('intakt')->filter('#tour-caption');

        self::assertCount(1, $caption);
        self::assertNotNull($caption->attr('hidden'));
    }

    public function testWithTheTourOffTheBoardHoldsNoCaption(): void
    {
        $this->givenUnrelatedReviews();

        self::assertCount(0, $this->boardWithTheTour('')->filter('#tour-caption'));
    }

    public function testReplaysStartedAsA1B1A2CaptionB1(): void
    {
        $this->givenUnrelatedReviews();
        $this->startDemoRound('change-a', 'a1', 1);
        $this->startDemoRound('change-b', 'b1', 1);
        $this->startDemoRound('change-a', 'a2', 2);

        self::assertSame('b1', $this->captionOfTheBoard()->attr('data-round'));
    }

    public function testReplaysStartedAsA1A2CaptionA2(): void
    {
        $this->givenUnrelatedReviews();
        $this->startDemoRound('change-a', 'a1', 1);
        $this->startDemoRound('change-a', 'a2', 2);

        $caption = $this->captionOfTheBoard();

        self::assertSame('a2', $caption->attr('data-round'));
        self::assertSame('change-arrives', $caption->attr('data-stage'));
    }

    public function testALiveA1WithAReplayedA2LeavesTheCaptionBeforeTheRun(): void
    {
        $this->givenUnrelatedReviews();
        $this->storeRoundAs('a1', ReplayMark::Live);
        $this->storeRoundAs('a2', ReplayMark::Replay);
        $this->startDemoRound('change-a', 'a1', 1);
        $this->startDemoRound('change-a', 'a2', 2);

        $caption = $this->boardWithTheTour('intakt')->filter('#tour-caption');

        self::assertNotNull($caption->attr('hidden'));
        self::assertNull($caption->attr('data-round'));
    }

    protected function setUp(): void
    {
        $this->saved = ['server' => $_SERVER[self::VARIABLE] ?? null, 'env' => $_ENV[self::VARIABLE] ?? null];
        parent::setUp();
        $this->publishedStatusRead = function (): ?ReviewStatus {
            ++$this->statusReads;

            return null;
        };
        $this->flagAsReplay(CreateDemoProjectCommand::NAME);
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::VARIABLE], $_ENV[self::VARIABLE]);
        if (null !== $this->saved['server']) {
            $_SERVER[self::VARIABLE] = $this->saved['server'];
        }
        if (null !== $this->saved['env']) {
            $_ENV[self::VARIABLE] = $this->saved['env'];
        }

        parent::tearDown();
    }

    // Each its own one-round review of another project, because that is the history the board timed out on (#5329).
    private function givenUnrelatedReviews(): void
    {
        foreach (range(1, self::UNRELATED_REVIEWS) as $review) {
            self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewStarted, sprintf('{"round":"other-%d","project":"sample","reviewers":2,"change":"change-%d","number":1}', $review, $review)))->succeeded());
        }
    }

    private function startDemoRound(string $change, string $round, int $number): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::ReviewStarted, sprintf('{"round":"%s","project":"%s","reviewers":2,"change":"%s","number":%d,"replay_factor":4.0}', $round, CreateDemoProjectCommand::NAME, $change, $number)))->succeeded());
    }

    /**
     * @return array{full_reads: int, replay_marks: int, status_reads: int}
     */
    private function costOfTheBoardWithTheTour(string $composeService): array
    {
        $fullReads = $this->ledger->fullReads();
        $marks = count($this->roundsAskedForTheirReplayMark());
        $statusReads = $this->statusReads;

        $this->boardWithTheTour($composeService);

        return [
            'full_reads' => $this->ledger->fullReads() - $fullReads,
            'replay_marks' => count($this->roundsAskedForTheirReplayMark()) - $marks,
            'status_reads' => $this->statusReads - $statusReads,
        ];
    }

    private function captionOfTheBoard(): Crawler
    {
        $caption = $this->boardWithTheTour('intakt')->filter('aside#tour-caption');
        self::assertCount(1, $caption);

        return $caption;
    }

    private function boardWithTheTour(string $composeService): Crawler
    {
        $_SERVER[self::VARIABLE] = $_ENV[self::VARIABLE] = $composeService;
        $response = $this->anotherWorker()->handle(Request::create('http://localhost:7780/'));
        self::assertSame(200, $response->getStatusCode());

        return new Crawler((string) $response->getContent(), 'http://localhost:7780/');
    }
}
