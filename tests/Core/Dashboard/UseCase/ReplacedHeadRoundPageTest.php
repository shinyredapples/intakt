<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Domain\ReviewOutcome;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController;
use Intakt\Core\Dashboard\UseCase\ShowReview\ShowReviewController;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\ReviewChange\StoredRoundEndingLookup;
use Intakt\Core\Review\UseCase\ReviewChange\StoredRoundEndings;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Intakt\Core\Watcher\Contract\ReplacedHeads;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

// On stored rounds and the shipped wiring, because the end is read from the reviewers' rows and no ledger line of the round names it.
#[Group('persistence')]
#[CoversClass(StoredRoundEndings::class)]
#[CoversClass(StoredRoundEndingLookup::class)]
#[CoversClass(ReviewerPanels::class)]
#[UsesClass(LedgerRounds::class)]
#[UsesClass(ReviewOutcome::class)]
#[UsesClass(ShowBoardController::class)]
#[UsesClass(ShowReviewController::class)]
final class ReplacedHeadRoundPageTest extends WebTestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/5958';

    private KernelBrowser $browser;

    private RoundFixture $fixture;

    private bool $replaced = false;

    public function testTheBoardShowsARoundThatEndedWithItsReplacedHeadAsBlockedAndNobodyWorkingOnIt(): void
    {
        $round = $this->roundEndedWithItsReplacedHead();

        $page = $this->browser->request('GET', '/?board');

        self::assertResponseIsSuccessful();
        self::assertSame('Blocked', $page->filter('.board a.card[href="/reviews/'.$round.'"] .outcome .chip')->text());
        self::assertCount(1, $page->filter('p#working-now.working-none'));
        self::assertSame(RoundState::Collecting, $this->fixture->round($round)->state());
    }

    public function testTheBoardShowsACurrentRoundAsInProgress(): void
    {
        $round = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);

        $page = $this->browser->request('GET', '/?board');

        self::assertCount(0, $page->filter('.board a.card[href="/reviews/'.$round.'"] .outcome'));
        self::assertCount(0, $page->filter('p#working-now.working-none'));
    }

    public function testTheReviewPageNamesTheReplacedHeadAsTheReasonAndShowsNothingInProgress(): void
    {
        $round = $this->roundEndedWithItsReplacedHead();

        $page = $this->browser->request('GET', '/reviews/'.$round);

        self::assertResponseIsSuccessful();
        self::assertSame('Blocked: '.RoundReviewer::HEAD_REPLACED, $page->filter('.verdict-card .verdict-words')->text());
        self::assertCount(0, $page->filter('#review-state-block, form.stop-round'));
    }

    public function testTheFullRecordNamesTheReplacedHeadUnderTheRound(): void
    {
        $round = $this->roundEndedWithItsReplacedHead();

        $page = $this->browser->request('GET', '/reviews/'.$round.'/record');

        self::assertSame('Blocked: '.RoundReviewer::HEAD_REPLACED, $page->filter('#round-'.$round.'-ending')->text());
        self::assertCount(0, $page->filter('#live-log-pane, form.stop-reviewer'));
    }

    public function testAVerdictBesideAReviewerThatEndedWithItsReplacedHeadLeavesTheRoundEnded(): void
    {
        $round = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        [$first, $second] = $this->fixture->bus->messages;
        $this->fixture->deliver($first, new VerdictPerRole());
        $this->replaced = true;
        $this->fixture->deliver($second, new VerdictPerRole());

        $page = $this->browser->request('GET', '/reviews/'.$round);

        self::assertSame([ReviewerState::Verdict, ReviewerState::Blocked], array_map(static fn (RoundReviewer $reviewer): ReviewerState => $reviewer->state(), $this->fixture->round($round)->reviewers()));
        self::assertSame('Blocked: '.RoundReviewer::HEAD_REPLACED, $page->filter('.verdict-card .verdict-words')->text());
        self::assertCount(0, $page->filter('#review-state-block'));
    }

    protected function setUp(): void
    {
        $this->browser = self::createClient(server: ['HTTP_HOST' => 'localhost:7780']);
        $this->browser->disableReboot();
        // The fixture's time, so the round is within its upper wait and only the replaced head can end it.
        self::clockAt('2026-10-30 12:00:00 UTC');
        $watcher = self::createStub(ReplacedHeads::class);
        $watcher->method('wasReplaced')->willReturnCallback(fn (): bool => $this->replaced);
        $this->fixture = new RoundFixture(self::getContainer(), replacedHeads: $watcher);
    }

    private function roundEndedWithItsReplacedHead(): string
    {
        $round = $this->fixture->startAtHead(self::PULL, SampleIdentity::HEAD);
        $this->replaced = true;

        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, new VerdictPerRole());
        }

        return $round;
    }
}
