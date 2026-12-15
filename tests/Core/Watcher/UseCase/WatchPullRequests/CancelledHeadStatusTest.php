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
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\CancelledHeadStatus;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\DiscardedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CancelledHeadStatus::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(DiscardedRounds::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(HeadDecision::class)]
#[UsesClass(PublishedVerdict::class)]
#[UsesClass(ReviewToken::class)]
final class CancelledHeadStatusTest extends TestCase
{
    private const string HEAD = 'dddddddddddddddddddddddddddddddddddddddd';

    private RecordingForgeWrites $forge;
    private InMemoryLedger $lines;

    public function testACancelledHeadOfAReviewerForLoopProjectGetsAFailedStatusOnItsExactHeadWithTheCancelledReasonAndNoComment(): void
    {
        $this->publisher('reviewer-for-loop')->publishFor('alpha', $this->decided(HeadAdmission::CiCancelled));

        $verdict = $this->onlyPublished();
        self::assertSame(['alpha', '4', self::HEAD, HeadStatus::Failure, 'The CI run was cancelled and no newer run replaced it.', null], [$this->forge->published[0]['project'], $this->forge->published[0]['change'], $verdict->head->hash, $verdict->status, $verdict->description, $verdict->comment]);
    }

    public function testACancelledHeadOfALiveProjectThatWasNotHandedToIntaktGetsNoStatus(): void
    {
        $this->publisher('live')->publishFor('alpha', $this->decided(HeadAdmission::CiCancelled));

        self::assertSame([], $this->forge->published);
    }

    public function testACancelledHeadOfALiveProjectHandedToIntaktGetsTheFailedStatus(): void
    {
        $this->publisher('live', '4')->publishFor('alpha', $this->decided(HeadAdmission::CiCancelled));

        self::assertSame(HeadStatus::Failure, $this->onlyPublished()->status);
    }

    public function testAHandOverOfAnotherPullRequestLeavesALiveProjectsCancelledHeadWithoutAStatus(): void
    {
        $this->publisher('live', '5')->publishFor('alpha', $this->decided(HeadAdmission::CiCancelled));

        self::assertSame([], $this->forge->published);
    }

    public function testAHeadWithAFailedRunGetsNoStatusFromTheWatcher(): void
    {
        $this->publisher('reviewer-for-loop')->publishFor('alpha', $this->decided(HeadAdmission::Red));

        self::assertSame([], $this->forge->published);
    }

    public function testACancelledHeadWhoseCancelledLineIsRecordedIsNotPostedAgain(): void
    {
        $decision = $this->decided(HeadAdmission::CiCancelled);
        new WatcherLedger($this->lines)->headDecided('alpha', $decision);

        $this->publisher('reviewer-for-loop')->publishFor('alpha', $decision);

        self::assertSame([], $this->forge->published);
    }

    public function testACancelledHeadWhoseOnlyRecordedLineIsAFailedRunGetsTheStatus(): void
    {
        new WatcherLedger($this->lines)->headDecided('alpha', $this->decided(HeadAdmission::Red));

        $this->publisher('reviewer-for-loop')->publishFor('alpha', $this->decided(HeadAdmission::CiCancelled));

        self::assertCount(1, $this->forge->published);
    }

    public function testARefusedWriteReachesTheCaller(): void
    {
        $this->forge->refuses = true;

        $this->expectException(ForgeWriteFailed::class);

        $this->publisher('reviewer-for-loop')->publishFor('alpha', $this->decided(HeadAdmission::CiCancelled));
    }

    public function testTheTokenIsTheSameForTheSameHeadAndAnotherForAnotherHead(): void
    {
        $status = $this->publisher('reviewer-for-loop');
        $status->publishFor('alpha', $this->decided(HeadAdmission::CiCancelled));
        $status->publishFor('alpha', $this->decided(HeadAdmission::CiCancelled));
        $status->publishFor('alpha', $this->decided(HeadAdmission::CiCancelled, 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee'));

        $tokens = array_map(static fn (array $published): string => $published['verdict']->token->value, $this->forge->published);
        self::assertSame($tokens[0], $tokens[1]);
        self::assertNotSame($tokens[0], $tokens[2]);
        self::assertStringStartsWith('ci-cancelled-', $tokens[0]);
    }

    protected function setUp(): void
    {
        $this->forge = new RecordingForgeWrites();
        $this->lines = new InMemoryLedger();
    }

    private function publisher(string $mode, ?string $handedOver = null): CancelledHeadStatus
    {
        $openings = self::createStub(Ledger::class);
        $openings->method('readOfKind')->willReturn(new RecordedEvents(null === $handedOver ? [] : [$this->handedOver($handedOver)]));

        // No stored round, because a head with one is the handler test's case.
        $entities = self::createStub(EntityManagerInterface::class);
        $rounds = new StartedRounds($entities, new PendingHeads($entities, new MockClock()), new DiscardedRounds(self::createStub(MessageBusInterface::class), new NullLogger()));

        return new CancelledHeadStatus(new ConfiguredProjectModes(['alpha' => $mode]), new HandedOverChanges($openings), new WatcherLedger($this->lines), $this->forge, $rounds);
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

    private function onlyPublished(): PublishedVerdict
    {
        self::assertCount(1, $this->forge->published);

        return $this->forge->published[0]['verdict'];
    }
}
