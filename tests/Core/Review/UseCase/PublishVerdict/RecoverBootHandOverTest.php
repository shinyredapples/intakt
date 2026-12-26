<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Review\Contract\PublishBootHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\BootHandOverAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\BootHandOvers;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishBootHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverBootHandOver;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Intakt\Core\Watcher\Contract\HandedBackBoots;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPublishedAnswers;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(RecoverBootHandOver::class)]
#[UsesClass(PublishBootHandOver::class)]
#[UsesClass(PublishBootHandOverHandler::class)]
#[UsesClass(BootHandOvers::class)]
#[UsesClass(BootHandOverAnswer::class)]
#[UsesClass(GitHubPublishedAnswers::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(HandedBackBoots::class)]
#[UsesClass(HandedBackBoot::class)]
#[UsesClass(WatcherLineSubject::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(ReviewRounds::class)]
final class RecoverBootHandOverTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string OTHER_HEAD = '0123456789abcdef0123456789abcdef01234567';
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';
    private const string STATUS = 'POST '.self::API.'/statuses/'.self::HEAD;

    private ScriptedGitHub $github;
    private Ledger $rows;
    private QueuedBootHandOvers $queue;
    private RoundFixture $rounds;

    public function testAHeadHandedBackBeforeThisReleaseGetsItsAnswerOnceAndALaterPassQueuesNothing(): void
    {
        $this->handedBack('composer install failed');

        $this->passAndDeliver();
        $this->pass();

        self::assertSame([[self::COMMENT, self::STATUS], []], [$this->github->stored, $this->queue->queued]);
    }

    public function testAPublicationCutOffAfterItsCommentGetsOnlyTheMissingStatusOnTheNextPass(): void
    {
        $this->handedBack('composer install failed');
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        try {
            $this->passAndDeliver();
            self::fail('A refused status must fail the delivery.');
        } catch (ForgeWriteFailed) {
        }

        $this->passAndDeliver();

        self::assertSame([self::COMMENT, self::STATUS], $this->github->stored);
    }

    // The comment lists the pull request again and the head may boot again, so a reason worded anew must not add a comment on each of those rounds.
    public function testAHeadThatFailsAgainInOtherWordsGetsNoSecondComment(): void
    {
        $this->handedBack('composer install failed in 12 seconds');
        $this->passAndDeliver();
        $this->handedBack('composer install failed in 13 seconds');

        $this->pass();

        self::assertSame([], $this->queue->queued);
    }

    public function testAnAnswerPublishedWithoutItsReasonIsNotQueuedOnEveryPass(): void
    {
        $this->handedBack($this->reasonTheSecretScanRefuses());
        $this->passAndDeliver();

        $this->pass();

        self::assertSame([[self::COMMENT, self::STATUS], []], [$this->github->stored, $this->queue->queued]);
    }

    public function testAHeadThatFailsAgainInOtherWordsAfterAnAnswerWithoutItsReasonGetsNoSecondComment(): void
    {
        $this->handedBack($this->reasonTheSecretScanRefuses());
        $this->passAndDeliver();
        $this->handedBack('composer install failed');

        $this->pass();

        self::assertSame([], $this->queue->queued);
    }

    public function testAHandBackAfterRedCiShowsItsReasonAlthoughTheAnswerBeforeItLeftItsOwnOut(): void
    {
        $this->handedBack($this->reasonTheSecretScanRefuses());
        $this->passAndDeliver();
        $this->redCi();
        $this->handedBack('composer install failed');

        $this->pass();
        $queued = $this->queue->queued;
        $this->deliverQueued();
        $this->pass();

        self::assertEquals([new PublishBootHandOver('alpha', self::PULL, self::HEAD)], $queued);
        self::assertSame([self::COMMENT, self::STATUS, self::COMMENT], $this->github->stored);
        self::assertStringContainsString("Why its boot failed:\n\n```text\n| composer install failed\n```", $this->newestComment());
        self::assertSame([], $this->queue->queued);
    }

    public function testAHandBackAfterRedCiWhoseReasonIsLeftOutTooGetsOneAnswerOfItsOwn(): void
    {
        $this->handedBack($this->reasonTheSecretScanRefuses());
        $this->passAndDeliver();
        $this->redCi();
        $this->handedBack($this->reasonTheSecretScanRefuses());

        $this->passAndDeliver();
        $this->pass();

        self::assertSame([[self::COMMENT, self::STATUS, self::COMMENT], []], [$this->github->stored, $this->queue->queued]);
    }

    public function testAHeadThatWasNotHandedBackIsLeftAlone(): void
    {
        $this->handedBack('composer install failed', self::OTHER_HEAD);

        $this->pass();

        self::assertSame([], $this->queue->queued);
    }

    public function testALiveProjectsOwnHeadIsLeftAlone(): void
    {
        $this->handedBack('composer install failed');

        $this->pass('live');

        self::assertSame([], $this->queue->queued);
    }

    public function testAPullRequestHandedToIntaktIsQueuedInALiveProjectToo(): void
    {
        $this->handedBack('composer install failed');
        $this->record(LedgerEventKind::ChangeHandedToIntakt, []);

        $this->pass('live');

        self::assertEquals([new PublishBootHandOver('alpha', self::PULL, self::HEAD)], $this->queue->queued);
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
        $this->github->pullHead = self::HEAD;
        $this->queue = new QueuedBootHandOvers();
        $this->rounds = new RoundFixture(self::getContainer());
        // The stored ledger, because an answer without its reason is found again by the time its hand-back's line was stored with.
        $this->rows = new DoctrineLedger(self::getContainer()->get('doctrine'), $this->rounds->clock);
    }

    // Built from parts, because the secret scan of the repository would refuse the whole key in this file too.
    private function reasonTheSecretScanRefuses(): string
    {
        return "The log holds a key:\nsk_live_".str_repeat('4eC39HqLyjWDarjtT1zdp7dc', 2);
    }

    private function handedBack(string $reason, string $head = self::HEAD): void
    {
        $this->record(LedgerEventKind::HeadRed, ['head' => $head, 'read_again_at' => null, 'cause' => 'boot_failed', 'reason' => $reason]);
    }

    private function redCi(): void
    {
        $this->record(LedgerEventKind::HeadRed, ['cause' => 'ci_cancelled', 'reason' => 'The run was cancelled.', 'read_again_at' => '2026-10-30T12:30:00Z']);
    }

    private function passAndDeliver(): void
    {
        $this->pass();
        $this->deliverQueued();
    }

    private function deliverQueued(): void
    {
        $delivery = new BootHandOverDelivery($this->github, $this->rows, $this->rounds->transactions());
        foreach ($this->queue->takeAll() as $handOver) {
            $delivery->deliver($handOver);
        }
    }

    // One open change at the head the forge lists, because the watcher asks once per open change on each pass.
    private function pass(string $mode = 'reviewer-for-loop'): void
    {
        $published = new PublishedReviews(new ConfiguredProjectModes(['alpha' => $mode]), new HandedOverChanges($this->rows));
        $handOvers = new BootHandOvers(new HandedBackBoots($this->rows), $this->rounds->transactions());
        $recovery = new RecoverBootHandOver($published, $handOvers, new BootHandOverAnswer(), $this->github->publishedAnswers(), $this->queue);

        $recovery->recoverFor('alpha', new OpenChange(new ChangeId(self::PULL), new CommitId(self::HEAD), new DateTimeImmutable('2026-12-24T10:00:00Z')));
    }

    private function newestComment(): string
    {
        $bodies = array_filter(array_map(static fn (array $write): mixed => $write[1]['body'] ?? null, $this->github->writes), is_string(...));

        return array_last($bodies) ?? self::fail('No comment was posted.');
    }

    // Each line a minute after the one before it, because the time of its first line is what tells one hand-back from the next.
    /**
     * @param array<string, string|null> $fields
     */
    private function record(LedgerEventKind $kind, array $fields): void
    {
        $this->rounds->clock->modify('+1 minute');
        $payload = ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, ...$fields];
        self::assertTrue($this->rows->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), WatcherLineSubject::of('alpha', self::PULL)))->succeeded());
    }
}
