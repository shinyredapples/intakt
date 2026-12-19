<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublicationBusy;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishReviewCyclesHandOverHandler;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\VerdictPublication;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\HandOverComments;
use Intakt\Plugin\GitHubForge\Infrastructure\ShownReviewStatus;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictsWhileOpen;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

#[CoversClass(PublishReviewCyclesHandOverHandler::class)]
#[CoversClass(PublishReviewCyclesHandOver::class)]
#[CoversClass(ShownReviewStatus::class)]
#[CoversClass(HandOverComments::class)]
#[CoversClass(VerdictsWhileOpen::class)]
#[CoversClass(VerdictPublication::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublicationBusy::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
final class PublishReviewCyclesHandOverTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string LINE = 'Review cycles used up (4 of 4); handed over to the Maintainer';
    private const string SEVEN = 'Review cycles used up (7 of 7); handed over to the Maintainer';
    private const string STATUS = 'POST '.self::API.'/statuses/'.self::HEAD;
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';

    private RoundFixture $fixture;
    private ScriptedGitHub $github;
    private LockFactory $locks;
    private Ledger $handedToIntakt;
    private BufferingLogger $log;

    public function testAHandedOverHeadGetsOneLineCommentThenAnErrorStatusNamingTheLimit(): void
    {
        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.self::LINE."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => self::LINE]],
        ], $this->github->writes);
    }

    public function testARedeliveredHandOverWritesNeitherASecondCommentNorASecondStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);

        $handler($this->handOver());
        $handler($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testARedeliveryAfterARefusedStatusPostsOnlyTheStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        try {
            $handler($this->handOver());
            self::fail('A refused status must fail the publication for Messenger to retry.');
        } catch (ForgeWriteFailed) {
        }

        $handler($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testARedeliveryFindsTheStatusOnALaterPageAndWritesNoSecondStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $this->github->otherStatusContexts = 100;

        $handler($this->handOver());
        $handler($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testARedeliveryFindsTheStatusOnTheTenthAndLastPage(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $this->github->otherStatusContexts = 999;

        $handler($this->handOver());
        $handler($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testStatusesListedOnMoreThanTenPagesFailThePublicationWithoutWritingAStatus(): void
    {
        $this->github->otherStatusContexts = 1001;

        $this->expectException(ForgeWriteFailed::class);
        try {
            $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());
        } finally {
            self::assertSame([self::COMMENT], array_column($this->github->writes, 0));
        }
    }

    public function testADeliveryAfterTheHeadWasHandedOverAgainForAMissedCiStartGetsNoWrite(): void
    {
        $this->fixture->clock->sleep(60);
        $this->recordMissedCiStart();

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[], ['info']], [$this->github->writes, array_column($this->log->cleanLogs(), 0)]);
    }

    public function testAHeadHandedOverAtTheLimitAfterAMissedCiStartIsPublished(): void
    {
        $this->recordMissedCiStart();
        $this->fixture->clock->sleep(60);
        $this->recordHandOver();

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testAnUnreadableStatusFailsThePublicationWithoutWritingAStatus(): void
    {
        $this->github->statusesUnreadable = true;

        $this->expectException(ForgeWriteFailed::class);
        try {
            $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());
        } finally {
            self::assertSame([self::COMMENT], array_column($this->github->writes, 0));
        }
    }

    #[DataProvider('statusListsThatAreNoListOfObjects')]
    public function testAStatusListThatIsNoListOfObjectsFailsThePublicationWithoutWritingAStatus(string $list): void
    {
        $this->github->statusList = $list;

        $this->expectException(ForgeWriteFailed::class);
        try {
            $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());
        } finally {
            self::assertSame([self::COMMENT], array_column($this->github->writes, 0));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statusListsThatAreNoListOfObjects(): iterable
    {
        yield 'a null row' => ['[null]'];
        yield 'a null row after a status' => ['[{"context":"ci/other","state":"success"},null]'];
        yield 'a row that is a list' => ['[[]]'];
        yield 'an empty object in place of the list' => ['{}'];
        yield 'an object of statuses in place of the list' => ['{"0":{"context":"ci/other"}}'];
        yield 'no list at all' => ['null'];
    }

    public function testAnEmptyStatusListLeavesTheStatusToBeWritten(): void
    {
        $this->github->statusList = '[]';

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testTheDescriptionNamesTheLimitTheHandOverCarriesInBothPlaces(): void
    {
        $this->fixture->clock->sleep(60);
        $this->recordHandOverAt(7);

        $this->handler(['alpha' => 'reviewer-for-loop'])(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));

        self::assertSame('Review cycles used up (7 of 7); handed over to the Maintainer', $this->github->writes[1][1]['description'] ?? null);
    }

    public function testACommandQueuedAtAnEarlierLimitPublishesAndRecordsTheLimitOfTheNewestHandOver(): void
    {
        $this->fixture->clock->sleep(60);
        $this->recordHandOverAt(7);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.self::SEVEN."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => self::SEVEN]],
        ], $this->github->writes);
        self::assertSame([7], $this->recordedLimits());
    }

    public function testAHandOverRowWithoutALimitLeavesTheLimitTheCommandCarries(): void
    {
        $this->fixture->clock->sleep(60);
        $this->recordHandOverWith(['cycles' => 5]);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([self::LINE, [4]], [$this->github->writes[1][1]['description'] ?? null, $this->recordedLimits()]);
    }

    public function testASecondHandOverOfTheHeadAtAnotherLimitRewritesTheCommentBeforeTheStatusAndTheRecord(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->fixture->clock->sleep(60);
        $this->recordHandOverAt(7);

        $handler(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));

        self::assertSame([
            ['PATCH '.self::API.'/issues/comments/1', ['body' => '**Review by Intakt** (head abcdef012345) '.self::SEVEN."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => self::SEVEN]],
        ], array_slice($this->github->writes, 2));
        self::assertSame([4, 7], $this->recordedLimits());
    }

    public function testASecondHandOverOfTheHeadAtTheSameLimitWritesNeitherACommentNorAStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->fixture->clock->sleep(60);
        $this->recordHandOverAt(4);

        $handler($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testARefusedRewriteOfTheCommentFailsThePublicationBeforeTheStatusAndTheRecord(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->fixture->clock->sleep(60);
        $this->recordHandOverAt(7);
        $this->github->refuseOnce('/issues/comments/1', 502);

        try {
            $handler(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));
            self::fail('A refused rewrite must fail the publication for Messenger to retry.');
        } catch (ForgeWriteFailed) {
        }

        self::assertSame([[self::COMMENT, self::STATUS, 'PATCH '.self::API.'/issues/comments/1'], [4]], [array_column($this->github->writes, 0), $this->recordedLimits()]);
    }

    public function testARewriteCutOffBeforeItsStatusGetsOnlyTheStatusOnTheRedelivery(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->fixture->clock->sleep(60);
        $this->recordHandOverAt(7);
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        try {
            $handler(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));
            self::fail('A refused status must fail the publication for Messenger to retry.');
        } catch (ForgeWriteFailed) {
        }

        $handler(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));

        self::assertSame([self::STATUS], array_slice(array_column($this->github->writes, 0), 4));
        self::assertSame([4, 7], $this->recordedLimits());
    }

    public function testASecondHandOverOfAHeadThatMovedOnLeavesTheEarlierCommentAsItIs(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->fixture->clock->sleep(60);
        $this->recordHandOverAt(7);
        $this->github->pull = ['head' => ['sha' => str_repeat('b', 40)]];

        $handler(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));

        self::assertSame([[self::COMMENT, self::STATUS], [4]], [array_column($this->github->writes, 0), $this->recordedLimits()]);
        self::assertSame(['info'], array_column($this->github->log->cleanLogs(), 0));
    }

    public function testAPublishedHandOverIsRecordedWithItsLimit(): void
    {
        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        $recorded = $this->fixture->ledger()->newestOfKind(LedgerEventKind::ReviewCyclesHandoverPublished);
        self::assertSame(['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'limit' => 4], json_decode((string) $recorded?->event->payload, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testAHeadThatMovedOnGetsNoWrite(): void
    {
        $this->github->pull = ['head' => ['sha' => str_repeat('b', 40)]];

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[], null], [$this->github->writes, $this->fixture->ledger()->newestOfKind(LedgerEventKind::ReviewCyclesHandoverPublished)]);
        self::assertSame(['info'], array_column($this->github->log->cleanLogs(), 0));
    }

    public function testAClosedPullRequestGetsNoWrite(): void
    {
        $this->github->pullState = 'closed';

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[], ['info']], [$this->github->writes, array_column($this->github->log->cleanLogs(), 0)]);
    }

    public function testAHeadWithAVerdictPublishedAfterItsHandOverGetsNoWrite(): void
    {
        $this->fixture->clock->sleep(60);
        $this->publishedVerdictOnTheHead();

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[], ['info']], [$this->github->writes, array_column($this->log->cleanLogs(), 0)]);
    }

    public function testAVerdictPublishedBeforeTheHandOverLeavesItToBePublished(): void
    {
        $this->publishedVerdictOnTheHead();
        $this->fixture->clock->sleep(60);
        $this->recordHandOver();

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testAHandOverWithoutItsLedgerRowIsLoggedAndPublishesNothing(): void
    {
        $this->handler(['alpha' => 'reviewer-for-loop'])(new PublishReviewCyclesHandOver('alpha', self::PULL, str_repeat('c', 40), 4));

        self::assertSame([[], ['warning']], [$this->github->writes, array_column($this->log->cleanLogs(), 0)]);
    }

    public function testTwoOverlappingDeliveriesLeaveOneCommentAndOneStatus(): void
    {
        $first = $this->handler(['alpha' => 'reviewer-for-loop']);
        $second = $this->handler(['alpha' => 'reviewer-for-loop']);
        $refused = false;
        $this->github->duringPullRead = function () use ($second, &$refused): void {
            $this->github->duringPullRead = null;
            try {
                $second($this->handOver());
            } catch (PublicationBusy) {
                $refused = true;
            }
        };

        $first($this->handOver());
        $second($this->handOver());

        self::assertSame([true, [self::COMMENT, self::STATUS]], [$refused, array_column($this->github->writes, 0)]);
    }

    public function testAHeadOfALiveProjectWhosePullRequestIsNotHandedToIntaktGetsNoWrite(): void
    {
        $this->handler([])($this->handOver());

        self::assertSame([], $this->github->writes);
    }

    public function testAHeadOfALiveProjectWhosePullRequestIsHandedToIntaktIsPublished(): void
    {
        $handedOver = new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD], JSON_THROW_ON_ERROR));
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKind')->willReturn(new RecordedEvents([new RecordedEvent(Uuid::v7(), $handedOver, new DateTimeImmutable('2026-12-18T10:00:00Z'))]));
        $this->handedToIntakt = $ledger;

        $this->handler([])($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testAHeadOfALocalBranchIsLoggedAndPublishesNothing(): void
    {
        $this->recordHandOverOf('feature/widgets');

        $this->handler(['alpha' => 'reviewer-for-loop'])(new PublishReviewCyclesHandOver('alpha', 'feature/widgets', self::HEAD, 4));

        self::assertSame([], $this->github->writes);
        self::assertSame(['warning'], array_column($this->log->cleanLogs(), 0));
    }

    public function testAHandOverWhileAVerdictOfTheChangeIsBeingPublishedIsRefusedForMessengerToBringBack(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $refused = false;

        new ChangePublications($this->locks)->whileHeld('alpha', self::PULL, function () use ($handler, &$refused): void {
            try {
                $handler($this->handOver());
            } catch (PublicationBusy) {
                $refused = true;
            }
        });

        self::assertSame([true, []], [$refused, $this->github->writes]);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->github = new ScriptedGitHub();
        $this->github->pull = ['head' => ['sha' => self::HEAD]];
        $this->locks = new LockFactory(new InMemoryStore());
        $this->handedToIntakt = new InMemoryLedger();
        $this->log = new BufferingLogger();
        $this->recordHandOver();
    }

    /**
     * @param array<string, string> $modes
     */
    private function handler(array $modes): PublishReviewCyclesHandOverHandler
    {
        $published = new PublishedReviews(new ConfiguredProjectModes($modes), new HandedOverChanges($this->handedToIntakt));

        return new PublishReviewCyclesHandOverHandler($published, $this->github->forge(), new ChangePublications($this->locks), $this->fixture->transactions(), $this->fixture->ledger(), $this->log);
    }

    private function handOver(): PublishReviewCyclesHandOver
    {
        return new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 4);
    }

    private function recordHandOver(): void
    {
        $this->recordHandOverOf(self::PULL);
    }

    // Appended as the lane appends it, at the fixture's time, so a verdict published a minute later is after the hand-over.
    private function recordHandOverOf(string $change): void
    {
        $payload = json_encode(['project' => 'alpha', 'change' => $change, 'head' => self::HEAD, 'cause' => 'review_cycles', 'cycles' => 4, 'limit' => 4], JSON_THROW_ON_ERROR);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::ReviewCyclesHandedOver, $payload, 'alpha'))->succeeded());
    }

    // Seven cycles completed, so the same count is out of cycles under each limit a test hands the head over at.
    private function recordHandOverAt(int $limit): void
    {
        $this->recordHandOverWith(['cycles' => 7, 'limit' => $limit]);
    }

    /**
     * @param array<string, int> $numbers
     */
    private function recordHandOverWith(array $numbers): void
    {
        $payload = json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'cause' => 'review_cycles', ...$numbers], JSON_THROW_ON_ERROR);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::ReviewCyclesHandedOver, $payload, 'alpha'))->succeeded());
    }

    /**
     * @return list<mixed>
     */
    private function recordedLimits(): array
    {
        $limits = [];
        foreach ($this->fixture->ledger()->readOfKindAbout(LedgerEventKind::ReviewCyclesHandoverPublished, 'alpha') as $recorded) {
            $limits[] = ((array) json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR))['limit'] ?? null;
        }

        return $limits;
    }

    private function recordMissedCiStart(): void
    {
        $payload = json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'cause' => 'ci_never_started'], JSON_THROW_ON_ERROR);
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::CiStartHandedOver, $payload, 'alpha'))->succeeded());
    }

    private function publishedVerdictOnTheHead(): void
    {
        $rounds = $this->fixture->transactions();
        $rounds->recordPublication($rounds->stored($this->fixture->startAtHead(self::PULL, self::HEAD)), HeadStatus::Failure, OwnerFindings::None);
    }

    private function marker(): string
    {
        return sprintf(GitHubForge::VERDICT_MARKER, 'review-cycles-'.hash('sha256', json_encode(['alpha', self::PULL, self::HEAD], JSON_THROW_ON_ERROR)));
    }
}
