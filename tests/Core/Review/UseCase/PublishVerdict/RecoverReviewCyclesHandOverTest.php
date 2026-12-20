<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LaterVerdicts;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishReviewCyclesHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverReviewCyclesHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleClaim;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleHandOvers;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPublishedAnswers;
use Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane\QueuedCycleHandOvers;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

#[CoversClass(RecoverReviewCyclesHandOver::class)]
#[CoversClass(ReviewCycleHandOvers::class)]
#[CoversClass(ReviewCycleAnswer::class)]
#[CoversClass(GitHubPublishedAnswers::class)]
#[UsesClass(ReviewCycleClaim::class)]
#[UsesClass(PublishReviewCyclesHandOver::class)]
#[UsesClass(PublishReviewCyclesHandOverHandler::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(ChangeAddress::class)]
final class RecoverReviewCyclesHandOverTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string OTHER_HEAD = '0123456789abcdef0123456789abcdef01234567';
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';
    private const string STATUS = 'POST '.self::API.'/statuses/'.self::HEAD;
    private const string LEGACY_CLAIM = '0193c2a1-7b4e-7d10-9a51-3f0c2b8e4d61';

    private ScriptedGitHub $github;
    private LockFactory $locks;
    private InMemoryLedger $claims;
    private Ledger $ledger;
    private QueuedCycleHandOvers $queue;
    private BufferingLogger $log;
    private bool $verdictAfter = false;
    private int $delivered = 0;
    /** @var array<string, mixed> */
    private array $verified = [];

    public function testAHandOverWithNothingPublishedGetsItsCommentAndStatusOnceAndALaterPassWritesNeither(): void
    {
        $this->claimCycles(4, 4);

        $this->passAndDeliver();
        $writesAfterTheFirst = $this->counts();
        $this->passAndDeliver();

        self::assertSame([['comments' => 1, 'statuses' => 1, 'queued' => 1], ['comments' => 1, 'statuses' => 1, 'queued' => 1]], [$writesAfterTheFirst, $this->counts()]);
    }

    public function testASettingChangedToSevenAfterSixCompletedCyclesUnderFourStillPublishesFourOfFour(): void
    {
        $this->claimCycles(6, 4);

        $this->passAndDeliver();

        self::assertSame('Review cycles used up (4 of 4); handed over to the Maintainer', $this->github->writes[1][1]['description'] ?? null);
    }

    public function testAPublicationCutOffAfterItsCommentGetsOnlyTheMissingStatusOnTheNextPass(): void
    {
        $this->claimCycles(4, 4);
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        $this->pass();
        try {
            $this->deliver();
            self::fail('A refused status must fail the delivery.');
        } catch (ForgeWriteFailed) {
        }

        $this->passAndDeliver();
        $this->passAndDeliver();

        self::assertSame([self::COMMENT, self::STATUS, self::STATUS], array_column($this->github->writes, 0));
        self::assertSame(['comments' => 1, 'statuses' => 1, 'queued' => 2], $this->counts());
    }

    public function testAnOlderHandOverWithoutARecordedLimitUsesTheVerifiedOne(): void
    {
        $this->ledger = $this->legacyClaim();
        $this->verified = [self::LEGACY_CLAIM => 4];

        $this->passAndDeliver();

        self::assertSame('Review cycles used up (4 of 4); handed over to the Maintainer', $this->github->writes[1][1]['description'] ?? null);
    }

    public function testAnOlderHandOverWithoutAVerifiedLimitWritesAndSchedulesNothingAndLogsWhatToConfirm(): void
    {
        $this->ledger = $this->legacyClaim();

        $this->passAndDeliver();

        $logs = $this->log->cleanLogs();
        self::assertSame([[], 0, ['warning'], [self::LEGACY_CLAIM]], [$this->github->writes, count($this->queue->queued), array_column($logs, 0), array_column(array_column($logs, 2), 'event')]);
    }

    public function testAHeadWhoseNewestHandOverIsAMissedCiStartIsLeftAlone(): void
    {
        $this->claimCycles(4, 4);
        $this->record(LedgerEventKind::CiStartHandedOver, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'cause' => 'never_started']);

        $this->passAndDeliver();

        self::assertSame([], $this->github->writes);
        self::assertSame(0, count($this->queue->queued));
    }

    public function testAHeadWithoutAHandOverIsLeftAlone(): void
    {
        $this->passAndDeliver();

        self::assertSame(0, count($this->queue->queued));
    }

    public function testAHandOverOfAnotherHeadIsNotPublishedForTheCurrentOne(): void
    {
        $this->claimCycles(4, 4, self::OTHER_HEAD);

        $this->passAndDeliver();

        self::assertSame(0, count($this->queue->queued));
    }

    public function testAProjectInLiveModeIsLeftAlone(): void
    {
        $this->claimCycles(4, 4);

        $this->passAndDeliver('live');

        self::assertSame(0, count($this->queue->queued));
    }

    public function testAHeadWithALaterVerdictIsLeftAlone(): void
    {
        $this->claimCycles(4, 4);
        $this->verdictAfter = true;

        $this->passAndDeliver();

        self::assertSame([0, []], [count($this->queue->queued), $this->github->writes]);
    }

    public function testAHeadThatMovedBetweenThePassAndTheDeliveryGetsNothing(): void
    {
        $this->claimCycles(4, 4);
        $this->pass();

        $this->github->pullHead = self::OTHER_HEAD;
        $this->deliver();

        self::assertSame([1, []], [count($this->queue->queued), $this->github->writes]);
    }

    public function testAChangeClosedBetweenThePassAndTheDeliveryGetsNothing(): void
    {
        $this->claimCycles(4, 4);
        $this->pass();

        $this->github->pullState = 'closed';
        $this->deliver();

        self::assertSame([1, []], [count($this->queue->queued), $this->github->writes]);
    }

    public function testASecondHandOverAtANewLimitGetsItsOwnCommentAndStatusAndThenNothingMore(): void
    {
        $this->claimCycles(4, 4);
        $this->passAndDeliver();
        $this->claimCycles(7, 7);

        $this->passAndDeliver();
        $this->passAndDeliver();

        self::assertSame([self::COMMENT, self::STATUS, self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
        self::assertSame('Review cycles used up (7 of 7); handed over to the Maintainer', $this->github->writes[3][1]['description'] ?? null);
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
        $this->github->pullHead = self::HEAD;
        $this->locks = new LockFactory(new InMemoryStore());
        $this->claims = new InMemoryLedger();
        $this->ledger = $this->claims;
        $this->queue = new QueuedCycleHandOvers();
        $this->log = new BufferingLogger();
    }

    private function claimCycles(int $cycles, int $limit, string $head = self::HEAD): void
    {
        $this->record(LedgerEventKind::ReviewCyclesHandedOver, ['project' => 'alpha', 'change' => self::PULL, 'head' => $head, 'cause' => 'review_cycles', 'cycles' => $cycles, 'limit' => $limit]);
    }

    private function passAndDeliver(string $mode = 'reviewer-for-loop'): void
    {
        $this->pass($mode);
        $this->deliver($mode);
    }

    // One open change at the head the forge lists, because the watcher asks the recovery once per open change on each pass.
    private function pass(string $mode = 'reviewer-for-loop'): void
    {
        $handOvers = new ReviewCycleHandOvers($this->ledger, $this->log, $this->verified);
        $recovery = new RecoverReviewCyclesHandOver(new ConfiguredProjectModes(['alpha' => $mode]), $handOvers, new ReviewCycleAnswer(), $this->laterVerdicts(), $this->github->publishedAnswers(), $this->queue);

        $recovery->recoverFor('alpha', new OpenChange(new ChangeId(self::PULL), new CommitId(self::HEAD), new DateTimeImmutable('2026-12-20T10:00:00Z')));
    }

    // Only the commands not yet delivered, because a worker takes each queued command from the queue once.
    private function deliver(string $mode = 'reviewer-for-loop'): void
    {
        $published = new PublishedReviews(new ConfiguredProjectModes(['alpha' => $mode]), new HandedOverChanges($this->ledger));
        $handler = new PublishReviewCyclesHandOverHandler($published, $this->github->forge(), new ChangePublications($this->locks), new ReviewCycleHandOvers($this->ledger, $this->log, $this->verified), new ReviewCycleAnswer(), $this->laterVerdicts(), $this->log);
        $taken = $this->delivered;
        foreach (array_slice($this->queue->queued, $taken) as $command) {
            $this->delivered = ++$taken;
            $handler($command);
        }
    }

    private function laterVerdicts(): LaterVerdicts
    {
        $verdicts = self::createStub(LaterVerdicts::class);
        $verdicts->method('publishedSince')->willReturn($this->verdictAfter);

        return $verdicts;
    }

    /**
     * @return array{comments: int, statuses: int, queued: int}
     */
    private function counts(): array
    {
        return [
            'comments' => count(array_keys($this->github->stored, self::COMMENT, true)),
            'statuses' => count(array_keys($this->github->stored, self::STATUS, true)),
            'queued' => count($this->queue->queued),
        ];
    }

    /**
     * @param array<string, int|string> $payload
     */
    private function record(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->claims->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), (string) $payload['project']))->succeeded());
    }

    // A stub with a fixed id, because the in-memory ledger gives a read a new id each time and the verified limits are keyed by the event's id.
    private function legacyClaim(): Ledger
    {
        $payload = ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'cause' => 'review_cycles', 'cycles' => 6];
        $claim = new RecordedEvent(Uuid::fromString(self::LEGACY_CLAIM), new LedgerEvent(LedgerEventKind::ReviewCyclesHandedOver, json_encode($payload, JSON_THROW_ON_ERROR), 'alpha'), new DateTimeImmutable('2026-12-01T09:30:00Z'));
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback(static fn (Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents => new RecordedEvents(in_array(LedgerEventKind::ReviewCyclesHandedOver, $kinds, true) ? [$claim] : []));

        return $ledger;
    }
}
