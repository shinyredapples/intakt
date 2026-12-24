<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishSizeHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverSizeHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOverAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOverClaim;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOvers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPublishedAnswers;
use Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead\QueuedSizeHandOvers;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[CoversClass(RecoverSizeHandOver::class)]
#[CoversClass(SizeHandOvers::class)]
#[UsesClass(SizeHandOverAnswer::class)]
#[UsesClass(SizeHandOverClaim::class)]
#[UsesClass(GitHubPublishedAnswers::class)]
#[UsesClass(PublishSizeHandOver::class)]
#[UsesClass(PublishSizeHandOverHandler::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(ReviewRounds::class)]
final class RecoverSizeHandOverTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string OTHER_HEAD = '0123456789abcdef0123456789abcdef01234567';
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';
    private const string STATUS = 'POST '.self::API.'/statuses/'.self::HEAD;

    private ScriptedGitHub $github;
    private InMemoryLedger $rows;
    private QueuedSizeHandOvers $queue;
    private BufferingLogger $log;
    private RoundFixture $rounds;
    private int $delivered = 0;

    public function testASizeHandOverWithNothingPublishedGetsItsCommentAndStatusOnceAndALaterPassQueuesNothing(): void
    {
        $this->splitRequested(216370, 200000);

        $this->passAndDeliver();
        $this->passAndDeliver();

        self::assertSame([[self::COMMENT, self::STATUS], 1], [$this->github->stored, count($this->queue->queued)]);
        self::assertSame(['state' => 'error', 'context' => 'intakt/review', 'description' => 'Change over the review size limit (216370 of 200000 characters); handed over to the Maintainer'], $this->github->writes[1][1]);
    }

    public function testAChangeTooLargeToReadIsCaughtUpWithItsOwnTextAndOnlyOnce(): void
    {
        $this->splitRequested(null, 200000);

        $this->passAndDeliver();
        $this->passAndDeliver();

        self::assertSame([[self::COMMENT, self::STATUS], 1], [$this->github->stored, count($this->queue->queued)]);
        self::assertSame('Change over the review size limit (too large to read); handed over to the Maintainer', $this->github->writes[1][1]['description'] ?? null);
    }

    public function testAPublicationCutOffAfterItsCommentGetsOnlyTheMissingStatusOnTheNextPass(): void
    {
        $this->splitRequested(216370, 200000);
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        $this->pass();
        try {
            $this->deliver();
            self::fail('A refused status must fail the delivery.');
        } catch (ForgeWriteFailed) {
        }

        $this->passAndDeliver();
        $this->passAndDeliver();

        self::assertSame([[self::COMMENT, self::STATUS, self::STATUS], [self::COMMENT, self::STATUS], 2], [array_column($this->github->writes, 0), $this->github->stored, count($this->queue->queued)]);
    }

    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver])]
    #[TestWith([LedgerEventKind::CiStartHandedOver])]
    #[TestWith([LedgerEventKind::HeadSized])]
    public function testAHeadWithANewerDecisionThanItsSizeHandOverIsLeftAloneWithoutALogLine(LedgerEventKind $newer): void
    {
        $this->splitRequested(216370, 200000);
        $this->record($newer, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD]);

        $this->pass();

        self::assertSame([[], []], [$this->queue->queued, $this->log->cleanLogs()]);
    }

    public function testAHeadWithoutASizeHandOverIsLeftAloneWithoutALogLine(): void
    {
        $this->pass();

        self::assertSame([[], []], [$this->queue->queued, $this->log->cleanLogs()]);
    }

    public function testASizeHandOverOfAnotherHeadIsNotPublishedForTheCurrentOne(): void
    {
        $this->splitRequested(216370, 200000, self::OTHER_HEAD);

        $this->pass();

        self::assertSame([], $this->queue->queued);
    }

    // Two months on, because the in-memory ledger dates every row 2026-11-28 and the fixture's clock starts a month before.
    public function testAHeadWithALaterVerdictIsLeftAloneWithoutALogLine(): void
    {
        $this->splitRequested(216370, 200000);
        $this->rounds->clock->modify('+60 days');
        $this->rounds->publishedAtHead(self::PULL, self::HEAD);

        $this->pass();

        self::assertSame([[], []], [$this->queue->queued, $this->log->cleanLogs()]);
    }

    public function testAVerdictPublishedBetweenThePassAndTheDeliveryStopsTheDelivery(): void
    {
        $this->splitRequested(216370, 200000);
        $this->pass();
        $this->rounds->clock->modify('+60 days');
        $this->rounds->publishedAtHead(self::PULL, self::HEAD);

        $this->deliver();

        self::assertSame([1, [], ['A verdict of {head} was published after its hand-over for its size, so the hand-over is not published.']], [count($this->queue->queued), $this->github->writes, array_column($this->log->cleanLogs(), 1)]);
    }

    public function testAHeadThatMovedBetweenThePassAndTheDeliveryGetsNothing(): void
    {
        $this->splitRequested(216370, 200000);
        $this->pass();

        $this->github->pullHead = self::OTHER_HEAD;
        $this->deliver();

        self::assertSame([1, []], [count($this->queue->queued), $this->github->writes]);
    }

    public function testAChangeClosedBetweenThePassAndTheDeliveryGetsNothing(): void
    {
        $this->splitRequested(216370, 200000);
        $this->pass();

        $this->github->pullState = 'closed';
        $this->deliver();

        self::assertSame([1, []], [count($this->queue->queued), $this->github->writes]);
    }

    // With a fragment, because the hand-over is found under any spelling of the pull request, so the marker must not follow the listing's.
    public function testAListingThatSpellsTheChangeOtherwiseFindsThePublishedAnswerAndQueuesNothing(): void
    {
        $this->splitRequested(216370, 200000);
        $this->passAndDeliver();

        $this->pass(listed: self::PULL.'#hand-over');

        self::assertSame([[self::COMMENT, self::STATUS], 1], [$this->github->stored, count($this->queue->queued)]);
    }

    public function testAProjectOutsideReviewerForLoopModeIsLeftAlone(): void
    {
        $this->splitRequested(216370, 200000);

        $this->pass('live');

        self::assertSame([], $this->queue->queued);
    }

    /**
     * @param array<string, int|string> $numbers
     */
    #[TestWith([['limit' => 200000]])]
    #[TestWith([['characters' => 216370]])]
    #[TestWith([['characters' => 200000, 'limit' => 200000]])]
    public function testARowWithoutAReadableSizePastItsLimitQueuesNothingAndIsNotLoggedOnEveryPass(array $numbers): void
    {
        $this->record(LedgerEventKind::HeadSplitRequested, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, ...$numbers]);

        $this->pass();

        self::assertSame([[], []], [$this->queue->queued, $this->log->cleanLogs()]);
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
        $this->github->pullHead = self::HEAD;
        $this->rows = new InMemoryLedger();
        $this->queue = new QueuedSizeHandOvers();
        $this->log = new BufferingLogger();
        $this->rounds = new RoundFixture(self::getContainer());
    }

    private function splitRequested(?int $characters, int $limit, string $head = self::HEAD): void
    {
        $this->record(LedgerEventKind::HeadSplitRequested, ['project' => 'alpha', 'change' => self::PULL, 'head' => $head, 'characters' => $characters, 'limit' => $limit]);
    }

    private function passAndDeliver(): void
    {
        $this->pass();
        $this->deliver();
    }

    // One open change at the head the forge lists, because the watcher asks the recovery once per open change on each pass.
    private function pass(string $mode = 'reviewer-for-loop', string $listed = self::PULL): void
    {
        $handOvers = new SizeHandOvers($this->rows, $this->rounds->transactions(), $this->log);
        $recovery = new RecoverSizeHandOver(new ConfiguredProjectModes(['alpha' => $mode]), $handOvers, new SizeHandOverAnswer(), $this->github->publishedAnswers(), $this->queue);

        $recovery->recoverFor('alpha', new OpenChange(new ChangeId($listed), new CommitId(self::HEAD), new DateTimeImmutable('2026-12-24T10:00:00Z')));
    }

    // Only the commands not yet delivered, because a worker takes each queued command from the queue once.
    private function deliver(): void
    {
        $delivery = new SizeHandOverDelivery($this->github, $this->rows, $this->rounds->transactions(), log: $this->log);
        $taken = $this->delivered;
        foreach (array_slice($this->queue->queued, $taken) as $handOver) {
            $this->delivered = ++$taken;
            $delivery->deliver($handOver);
        }
    }

    /**
     * @param array<string, int|string|null> $payload
     */
    private function record(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->rows->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), 'alpha'))->succeeded());
    }
}
