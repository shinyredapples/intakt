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
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublicationBusy;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishReviewCyclesHandOverHandler;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

#[CoversClass(PublishReviewCyclesHandOverHandler::class)]
#[CoversClass(PublishReviewCyclesHandOver::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublicationBusy::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
final class PublishReviewCyclesHandOverTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string LINE = 'Review cycles used up (4 of 4); handed over to the Maintainer';
    private const string STATUS = 'POST '.self::API.'/statuses/'.self::HEAD;
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';

    private ScriptedGitHub $github;
    private LockFactory $locks;
    private Ledger $ledger;
    private BufferingLogger $log;

    public function testAHandedOverHeadGetsOneLineCommentThenAnErrorStatusNamingTheLimit(): void
    {
        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.self::LINE."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => self::LINE]],
        ], $this->github->writes);
    }

    public function testARedeliveredHandOverPostsNoSecondCommentAndNoSecondStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);

        $handler($this->handOver());
        $handler($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testARedeliveryAfterARefusedStatusPostsOnlyTheMissingStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        try {
            $handler($this->handOver());
            self::fail('A refused status must fail the publication for Messenger to retry.');
        } catch (ForgeWriteFailed) {
        }

        $handler($this->handOver());

        self::assertSame([[self::COMMENT, self::STATUS, self::STATUS], [self::COMMENT, self::STATUS]], [array_column($this->github->writes, 0), $this->github->stored]);
    }

    public function testAHeadThatAlreadyShowsTheStatusGetsOnlyTheMissingComment(): void
    {
        $this->github->standingStatuses = [['state' => 'error', 'context' => 'intakt/review', 'description' => self::LINE]];

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([self::COMMENT], $this->github->stored);
    }

    public function testAnOverlappingDeliveryIsRefusedDuringTheFirstOnesForgeCallAndItsRetryLeavesOneCommentAndOneStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $overlapping = [];
        $this->github->duringPullRead = function () use ($handler, &$overlapping): void {
            $this->github->duringPullRead = null;
            try {
                $handler($this->handOver());
            } catch (PublicationBusy) {
                $overlapping[] = 'busy';
            }
        };

        $handler($this->handOver());
        $handler($this->handOver());

        self::assertSame([['busy'], [self::COMMENT, self::STATUS]], [$overlapping, $this->github->stored]);
    }

    public function testAnUnreadableStatusListFailsTheDeliveryAndWritesNothing(): void
    {
        $this->github->statusAnswer = '{"state":"pending","statuses":[null]}';

        $this->expectException(ForgeReadFailed::class);
        try {
            $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());
        } finally {
            self::assertSame([], $this->github->writes);
        }
    }

    public function testTheDescriptionNamesTheConfiguredLimitInBothPlaces(): void
    {
        $this->handler(['alpha' => 'reviewer-for-loop'])(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));

        self::assertSame('Review cycles used up (7 of 7); handed over to the Maintainer', $this->github->writes[1][1]['description'] ?? null);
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
        $ledger->method('readOfKindsMentioning')->willReturn(new RecordedEvents([new RecordedEvent(Uuid::v7(), $handedOver, new DateTimeImmutable('2026-12-18T10:00:00Z'))]));
        $this->ledger = $ledger;

        $this->handler([])($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testAHeadOfALocalBranchIsLoggedAndPublishesNothing(): void
    {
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
        $this->github = new ScriptedGitHub();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->ledger = new InMemoryLedger();
        $this->log = new BufferingLogger();
    }

    /**
     * @param array<string, string> $modes
     */
    private function handler(array $modes): PublishReviewCyclesHandOverHandler
    {
        $published = new PublishedReviews(new ConfiguredProjectModes($modes), new HandedOverChanges($this->ledger));

        return new PublishReviewCyclesHandOverHandler($published, $this->github->forge(), new ChangePublications($this->locks), $this->log);
    }

    private function handOver(): PublishReviewCyclesHandOver
    {
        return new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 4);
    }

    private function marker(): string
    {
        return sprintf(GitHubForge::VERDICT_MARKER, 'review-cycles-'.hash('sha256', json_encode(['alpha', self::PULL, self::HEAD], JSON_THROW_ON_ERROR)));
    }
}
