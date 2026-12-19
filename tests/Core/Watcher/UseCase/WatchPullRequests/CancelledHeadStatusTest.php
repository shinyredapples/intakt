<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Domain\CancelledStatus;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\CancelledHeadStatus;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CancelledHeadStatus::class)]
#[CoversClass(CancelledStatus::class)]
#[CoversClass(PublishedReviews::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(DiscardedRounds::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(HeadDecision::class)]
#[UsesClass(PublishedVerdict::class)]
#[UsesClass(ReviewToken::class)]
final class CancelledHeadStatusTest extends TestCase
{
    private const string HEAD = 'dddddddddddddddddddddddddddddddddddddddd';
    private const string NEXT = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    private RecordingForgeWrites $forge;
    private RecordingLogger $logger;
    private WatcherLedger $lines;
    private ?CancelledStatus $taken = null;

    public function testACancelledHeadOfAReviewerForLoopProjectGetsAFailedStatusOnItsExactHeadWithTheCancelledReasonAndNoComment(): void
    {
        $this->settle($this->publisher('reviewer-for-loop'), $this->decided(HeadAdmission::CiCancelled));

        $verdict = $this->onlyPublished();
        self::assertSame(['alpha', '4', self::HEAD, HeadStatus::Failure, 'The CI run was cancelled and no newer run replaced it.', null], [$this->forge->published[0]['project'], $this->forge->published[0]['change'], $verdict->head->hash, $verdict->status, $verdict->description, $verdict->comment]);
    }

    public function testACancelledHeadOfALiveProjectThatWasNotHandedToIntaktGetsNoStatus(): void
    {
        $this->settle($this->publisher('live'), $this->decided(HeadAdmission::CiCancelled));

        self::assertSame([], $this->forge->published);
    }

    public function testACancelledHeadOfALiveProjectHandedToIntaktGetsTheFailedStatus(): void
    {
        $this->settle($this->publisher('live', '4'), $this->decided(HeadAdmission::CiCancelled));

        self::assertSame(HeadStatus::Failure, $this->onlyPublished()->status);
    }

    public function testAHandOverOfAnotherPullRequestLeavesALiveProjectsCancelledHeadWithoutAStatus(): void
    {
        $this->settle($this->publisher('live', '5'), $this->decided(HeadAdmission::CiCancelled));

        self::assertSame([], $this->forge->published);
    }

    public function testAHeadWithAFailedRunGetsNoStatusFromTheWatcher(): void
    {
        $this->settle($this->publisher('reviewer-for-loop'), $this->decided(HeadAdmission::Red));

        self::assertSame([], $this->forge->published);
    }

    public function testACancelledLineWhoseStatusTheForgeTookIsNotPostedAgain(): void
    {
        $this->taken = new CancelledStatus('alpha', $this->decided(HeadAdmission::CiCancelled)->change, $this->recordedCancellation(self::HEAD));

        $this->settle($this->publisher('reviewer-for-loop'), $this->decided(HeadAdmission::CiCancelled));

        self::assertSame([], $this->forge->published);
    }

    public function testACancelledHeadGetsItsStatusThoughTheForgeTookOneOnAnEarlierHeadOfThePullRequest(): void
    {
        $this->taken = new CancelledStatus('alpha', $this->decided(HeadAdmission::CiCancelled)->change, $this->recordedCancellation(self::HEAD));

        $this->settle($this->publisher('reviewer-for-loop'), $this->decided(HeadAdmission::CiCancelled, self::NEXT));

        self::assertSame(self::NEXT, $this->onlyPublished()->head->hash);
    }

    public function testACancellationRecordedAgainAfterAFailedRunOfTheSameHeadGetsItsStatusThoughTheEarlierOneWasTaken(): void
    {
        $this->taken = new CancelledStatus('alpha', $this->decided(HeadAdmission::CiCancelled)->change, $this->recordedCancellation(self::HEAD));
        $this->lines->headDecided('alpha', $this->decided(HeadAdmission::Red));

        $this->settle($this->publisher('reviewer-for-loop'), $this->decided(HeadAdmission::CiCancelled));

        self::assertSame(self::HEAD, $this->onlyPublished()->head->hash);
    }

    public function testARefusedWriteIsLoggedAsARefusedPublicationInsteadOfReachingTheCaller(): void
    {
        $this->forge->refuses = true;

        $this->settle($this->publisher('reviewer-for-loop'), $this->decided(HeadAdmission::CiCancelled));

        self::assertCount(1, $this->logger->logged);
        self::assertStringContainsString('was refused', $this->logger->logged[0][0]);
    }

    public function testARefusedWriteLeavesTheHeadWithoutARecordSoTheNextCallSendsItAgain(): void
    {
        $this->forge->refuses = true;
        $status = $this->publisher('reviewer-for-loop');
        $this->settle($status, $this->decided(HeadAdmission::CiCancelled));
        $this->forge->refuses = false;

        $this->settle($status, $this->decided(HeadAdmission::CiCancelled));

        self::assertSame(self::HEAD, $this->onlyPublished()->head->hash);
    }

    public function testTheTokenIsTheSameForTheSameHeadAndAnotherForAnotherHead(): void
    {
        $status = $this->publisher('reviewer-for-loop');
        $this->settle($status, $this->decided(HeadAdmission::CiCancelled));
        $this->settle($status, $this->decided(HeadAdmission::CiCancelled));
        $this->settle($status, $this->decided(HeadAdmission::CiCancelled, self::NEXT));

        $tokens = array_map(static fn (array $published): string => $published['verdict']->token->value, $this->forge->published);
        self::assertSame($tokens[0], $tokens[1]);
        self::assertNotSame($tokens[0], $tokens[2]);
        self::assertStringStartsWith('ci-cancelled-', $tokens[0]);
    }

    protected function setUp(): void
    {
        $this->forge = new RecordingForgeWrites();
        $this->logger = new RecordingLogger();
        $this->lines = new WatcherLedger(new InMemoryLedger());
    }

    private function publisher(string $mode, ?string $handedOver = null): CancelledHeadStatus
    {
        $openings = self::createStub(Ledger::class);
        $openings->method('readOfKindsMentioning')->willReturn(new RecordedEvents(null === $handedOver ? [] : [$this->handedOver($handedOver)]));

        // No stored round, because a head with one is the handler test's case; the publication record is the one the test gives.
        $entities = self::createStub(EntityManagerInterface::class);
        $entities->method('find')->willReturnCallback(fn (): ?CancelledStatus => $this->taken);
        $rounds = new StartedRounds($entities, new PendingHeads($entities, new MockClock()), new DiscardedRounds(self::createStub(MessageBusInterface::class), new NullLogger()));

        return new CancelledHeadStatus(new PublishedReviews(new ConfiguredProjectModes(['alpha' => $mode]), new HandedOverChanges($openings)), $this->lines, $this->forge, $rounds, $entities, $this->logger);
    }

    private function handedOver(string $change): RecordedEvent
    {
        $payload = json_encode(['project' => 'alpha', 'change' => $change, 'head' => self::HEAD], JSON_THROW_ON_ERROR);

        return new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, $payload), new DateTimeImmutable('2026-11-02T09:00:00Z'));
    }

    private function decided(HeadAdmission $admission, string $head = self::HEAD): HeadDecision
    {
        return new HeadDecision(new OpenChange(new ChangeId('4'), new CommitId($head), new DateTimeImmutable('2026-11-02T09:30:00Z')), $admission, new DateTimeImmutable('2026-11-02T10:01:00Z'));
    }

    // The head's line first, because SettleHead writes it before the status and the status record names that line.
    private function settle(CancelledHeadStatus $status, HeadDecision $decision): void
    {
        $this->lines->headDecided('alpha', $decision);
        $status->publishFor('alpha', $decision);
    }

    private function onlyPublished(): PublishedVerdict
    {
        self::assertCount(1, $this->forge->published);

        return $this->forge->published[0]['verdict'];
    }

    private function recordedCancellation(string $head): Uuid
    {
        $decision = $this->decided(HeadAdmission::CiCancelled, $head);
        $this->lines->headDecided('alpha', $decision);
        $line = $this->lines->standingCancellation('alpha', $decision);
        self::assertInstanceOf(Uuid::class, $line);

        return $line;
    }
}
