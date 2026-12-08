<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Domain\ReviewerOutcome;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\UseCase\ShowReview\ShowReviewController;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\VerdictReceived;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\DomCrawler\Crawler;

// One approval that read the checkout and one that cited the change, so the page names each reviewer's own proof.
#[CoversClass(ShowReviewController::class)]
#[CoversClass(ReviewerOutcome::class)]
#[CoversClass(LedgerRounds::class)]
#[CoversClass(ApprovalProof::class)]
#[CoversClass(VerdictReceived::class)]
final class ReviewApprovalProofPageTest extends DashboardPageTestCase
{
    public function testEachReviewersFaceOnTheVerdictCardNamesTheProofItsApprovalCarried(): void
    {
        $this->givenAnApprovalOfEachProof();

        $faces = $this->browser->request('GET', '/reviews/round-1')->filter('.verdict-card .reviewer-faces .face');

        self::assertSame(['read the checkout', 'cited the change'], $faces->each(static fn (Crawler $face): string => $face->filter('.face-proof')->text()));
    }

    public function testEachReviewersStateInTheRecordNamesTheProofItsApprovalCarried(): void
    {
        $this->givenAnApprovalOfEachProof();

        $record = $this->browser->request('GET', '/reviews/round-1/record');

        self::assertStringContainsString('read the checkout', $record->filter('#round-round-1-reviewer-round-1-correctness-state')->text());
        self::assertStringContainsString('cited the change', $record->filter('#round-round-1-reviewer-round-1-security-state')->text());
    }

    public function testAnApprovalRecordedWithoutAProofNamesNone(): void
    {
        $this->ledger->startRoundOfQuorum('feat/thing', 'round-1', 'all');
        $this->ledger->answer('round-1', 'correctness', 0);
        $this->ledger->answer('round-1', 'security', 0);
        $this->ledger->judgeRound('round-1');

        $page = $this->browser->request('GET', '/reviews/round-1');

        self::assertCount(0, $page->filter('.face-proof'));
        self::assertStringNotContainsString('read the checkout', $page->text());
        self::assertStringNotContainsString('cited the change', $page->text());
    }

    // A failure after the answer replaces its row, so the proof of the earlier answer no longer stands for the reviewer.
    public function testAReviewerThatFailedAfterAnApprovalShowsNoProof(): void
    {
        $this->ledger->startRoundOfQuorum('feat/thing', 'round-1', 'all');
        $this->ledger->approveWithProof('round-1', 'correctness', ApprovalProof::CheckoutRead->value);
        $this->ledger->failReviewer('round-1', 'correctness', 'The provider refused the call.');

        $state = $this->browser->request('GET', '/reviews/round-1/record')->filter('#round-round-1-reviewer-round-1-correctness-state');

        self::assertStringNotContainsString('read the checkout', $state->text());
    }

    private function givenAnApprovalOfEachProof(): void
    {
        $this->ledger->startRoundOfQuorum('feat/thing', 'round-1', 'all');
        $this->ledger->approveWithProof('round-1', 'correctness', ApprovalProof::CheckoutRead->value);
        $this->ledger->approveWithProof('round-1', 'security', ApprovalProof::ChangeCited->value);
        $this->ledger->judgeRound('round-1');
    }
}
