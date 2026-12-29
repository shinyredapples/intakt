<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Dashboard\Domain\ProjectCard;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Intakt\Core\Dashboard\Infrastructure\ReplayMarks;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Merge\Contract\LandingBoard;
use Intakt\Core\Merge\Contract\LandingBoards;
use Intakt\Core\Merge\Infrastructure\StoredLandingBoards;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Infrastructure\StoredLatestRoundStatus;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;
use Intakt\Core\Watcher\Contract\GreenHeads;
use Intakt\Core\Watcher\Infrastructure\StoredGreenHeads;
use Intakt\Tests\Support\NoStoredReviewers;
use Intakt\Tests\Support\ReplayMarkBus;
use Intakt\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ProjectCards::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(ReplayMarks::class)]
#[UsesClass(LedgerOpenPullRequestCounts::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(LandingBoard::class)]
final class ProjectCardsWorkingOrderTest extends WebTestCase
{
    // A judged earlier round of the second change put it first in the order of judgments, so a sort by start time alone would have kept it first on the tie.
    public function testWorkingChangesThatStartedAtTheSameTimeKeepTheBoardsOrder(): void
    {
        self::createClient(server: ['HTTP_HOST' => 'localhost:7780']);
        $events = new RecordedEvents([
            $this->started('round-1', 'first-change', 1),
            $this->started('round-2', 'second-change', 1),
            $this->row(LedgerEventKind::JudgeDone, ['round' => 'round-2', 'act' => [], 'follow_ups' => []]),
            $this->started('round-3', 'second-change', 2),
        ]);
        $container = self::getContainer();
        // The board reads the whole ledger and the cards read the rows that place them, so both see the same rows.
        $container->set(Ledger::class, self::createConfiguredStub(Ledger::class, ['readInOrder' => $events, 'readOfKinds' => $events, 'readOfKind' => new RecordedEvents([]), 'readOfKindsFrom' => new RecordedEvents([]), 'readOfKindAfter' => new RecordedEvents([])]));
        $container->set(ReplayMarks::class, new ReplayMarks(new ReplayMarkBus()));
        // Empty slots in a database of their own, because the card reads the slot marks beside the open count and this test creates no schema.
        $slots = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $slots->executeStatement('CREATE TABLE build_slot (number INTEGER PRIMARY KEY, task BLOB, project TEXT, branch TEXT, on_expiring_room BOOLEAN NOT NULL DEFAULT 0)');
        $container->set(BuildSlots::class, new BuildSlots($slots));
        // A stub for the stored publication status, because the card reads it from the review_round table, which this test does not create.
        $container->set(StoredLatestRoundStatus::class, self::createStub(LatestRoundStatus::class));
        // An empty landing board, because the card reads the landing holder and queue from tables this test does not create.
        $container->set(StoredLandingBoards::class, self::createConfiguredStub(LandingBoards::class, ['of' => LandingBoard::empty()]));
        // No green head, because the card reads them from a table this test does not create.
        $container->set(StoredGreenHeads::class, self::createStub(GreenHeads::class));
        // No stored reviewer, because the end of an unjudged round is read from a table this test does not create.
        $container->set(ReviewerPanels::class, NoStoredReviewers::panels($container->get(EntityManagerInterface::class)));
        $cards = $container->get(ProjectCards::class);
        self::assertInstanceOf(ProjectCards::class, $cards);
        $pages = $container->get(LedgerReviewPages::class);
        self::assertInstanceOf(LedgerReviewPages::class, $pages);

        $card = array_find($cards->now(), static fn (ProjectCard $card): bool => 'alpha' === $card->name);
        self::assertInstanceOf(ProjectCard::class, $card);

        self::assertSame(['first-change', 'second-change'], array_column($pages->board()->workingNow(), 'title'));
        self::assertSame(['first-change', 'second-change'], array_column($card->working, 'title'));
    }

    private function started(string $round, string $change, int $number): RecordedEvent
    {
        return $this->row(LedgerEventKind::ReviewStarted, ['round' => $round, 'project' => 'alpha', 'reviewers' => 1, 'change' => $change, 'number' => $number]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function row(LedgerEventKind $kind, array $data): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent($kind, json_encode($data, JSON_THROW_ON_ERROR)), new DateTimeImmutable('2099-01-01T12:00:00+00:00'));
    }
}
