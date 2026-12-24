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
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublicationBusy;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishReviewCyclesHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleClaim;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleHandOvers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

#[CoversClass(PublishReviewCyclesHandOverHandler::class)]
#[CoversClass(PublishReviewCyclesHandOver::class)]
#[CoversClass(ReviewCycleHandOvers::class)]
#[CoversClass(ReviewCycleAnswer::class)]
#[UsesClass(ReviewCycleClaim::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(PublicationBusy::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(ReviewRounds::class)]
final class PublishReviewCyclesHandOverTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'https://api.github.com/repos/acme/widgets';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string OTHER_HEAD = '0123456789abcdef0123456789abcdef01234567';
    private const string LINE = 'Review cycles used up (4 of 4); handed over to the Maintainer';
    private const string STATUS = 'POST '.self::API.'/statuses/'.self::HEAD;
    private const string COMMENT = 'POST '.self::API.'/issues/7/comments';
    private const string LEGACY_CLAIM = '0193c2a1-7b4e-7d10-9a51-3f0c2b8e4d61';

    private ScriptedGitHub $github;
    private LockFactory $locks;
    private InMemoryLedger $claims;
    private Ledger $ledger;
    private BufferingLogger $log;
    private RoundFixture $rounds;
    /** @var array<string, mixed> */
    private array $verified = [];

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

    public function testTheDescriptionNamesTheLimitTheHandOverCarriesInBothPlaces(): void
    {
        $this->claims = new InMemoryLedger();
        $this->ledger = $this->claims;
        $this->claimCycles(self::HEAD, 7);

        $this->handler(['alpha' => 'reviewer-for-loop'])(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));

        self::assertSame('Review cycles used up (7 of 7); handed over to the Maintainer', $this->github->writes[1][1]['description'] ?? null);
    }

    public function testACommandQueuedAtFourPublishesTheLimitOfANewerCycleClaimOfTheSameHead(): void
    {
        $this->claimCycles(self::HEAD, 7);
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);

        $handler($this->handOver());
        $handler(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));

        $line = 'Review cycles used up (7 of 7); handed over to the Maintainer';
        self::assertSame([
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.$line."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => $line]],
        ], $this->github->writes);
    }

    public function testARetryAfterANewerCycleClaimFollowedARefusedStatusPostsOneCommentAndOneStatusStatingTheNewerLimit(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        try {
            $handler($this->handOver());
            self::fail('A refused status must fail the publication for Messenger to retry.');
        } catch (ForgeWriteFailed) {
        }
        $this->claimCycles(self::HEAD, 7);

        $handler($this->handOver());
        $handler($this->handOver());

        $line = 'Review cycles used up (7 of 7); handed over to the Maintainer';
        self::assertSame([
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.self::LINE."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => self::LINE]],
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.$line."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => $line]],
        ], $this->github->writes);
    }

    public function testASecondHandOverOfThePublishedHeadAtANewLimitPostsOneCommentStatingItBeforeItsStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->claimCycles(self::HEAD, 5);

        $handler(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 5));

        $line = 'Review cycles used up (5 of 5); handed over to the Maintainer';
        self::assertSame([
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.$line."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => $line]],
        ], array_slice($this->github->writes, 2));
    }

    public function testARedeliveredSecondHandOverAtTheSameLimitPostsNoSecondCommentAndNoSecondStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->claimCycles(self::HEAD, 5);

        $handler($this->handOver());
        $handler($this->handOver());

        self::assertSame([[self::COMMENT, self::STATUS, self::COMMENT, self::STATUS], [self::COMMENT, self::STATUS, self::COMMENT, self::STATUS]], [array_column($this->github->writes, 0), $this->github->stored]);
    }

    public function testASecondHandOverCutOffAfterItsCommentGetsOnlyTheMissingStatusOnTheNextPass(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->claimCycles(self::HEAD, 5);
        $this->github->refuseOnce('/statuses/'.self::HEAD, 502);
        try {
            $handler($this->handOver());
            self::fail('A refused status must fail the publication for Messenger to retry.');
        } catch (ForgeWriteFailed) {
        }

        $handler($this->handOver());

        self::assertSame([[self::COMMENT, self::STATUS, self::COMMENT, self::STATUS, self::STATUS], [self::COMMENT, self::STATUS, self::COMMENT, self::STATUS]], [array_column($this->github->writes, 0), $this->github->stored]);
    }

    public function testTwoOverlappingDeliveriesOfASecondHandOverLeaveOneNewCommentAndOneNewStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->claimCycles(self::HEAD, 5);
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

        self::assertSame([['busy'], [self::COMMENT, self::STATUS, self::COMMENT, self::STATUS]], [$overlapping, $this->github->stored]);
    }

    public function testASecondHandOverAtTheFirstLimitKeepsTheCommentItAlreadyHas(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->claimCycles(self::HEAD, 4);

        $handler($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], $this->github->stored);
    }

    public function testAHandOverBackAtTheFirstLimitFindsTheFirstCommentAndRestoresOnlyItsStatus(): void
    {
        $handler = $this->handler(['alpha' => 'reviewer-for-loop']);
        $handler($this->handOver());
        $this->claimCycles(self::HEAD, 5);
        $handler($this->handOver());
        $this->claimCycles(self::HEAD, 4);

        $handler($this->handOver());

        self::assertSame([[self::COMMENT, self::STATUS, self::COMMENT, self::STATUS, self::STATUS], self::LINE], [$this->github->stored, $this->github->writes[4][1]['description'] ?? null]);
    }

    public function testANewerSizeHandOverOfTheSameHeadSuppressesTheQueuedCycleAnswer(): void
    {
        $this->record(LedgerEventKind::HeadSplitRequested, ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'characters' => 216370, 'limit' => 200000]);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[], ['info']], [$this->github->writes, array_column($this->log->cleanLogs(), 0)]);
    }

    public function testAfterTheUpgradeAHeadWithOnlyThePreviousReleasesCommentGetsOnlyTheStatus(): void
    {
        $this->github->commentedBefore('**Review by Intakt** (head abcdef012345) '.self::LINE."\n\n".$this->marker());

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => self::LINE]]], $this->github->writes);
    }

    public function testAfterTheUpgradeAHeadWithThePreviousReleasesCommentAndStatusGetsNoWrite(): void
    {
        $this->github->commentedBefore('**Review by Intakt** (head abcdef012345) '.self::LINE."\n\n".$this->marker());
        $this->github->standingStatuses = [['state' => 'error', 'context' => 'intakt/review', 'description' => self::LINE]];

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([], $this->github->writes);
    }

    // Claims at 4 and 7 both before the first delivery, so the previous release posted 7 under the head-only marker.
    public function testAfterTheUpgradeTheCommentThePreviousReleasePostedAtTheNewerLimitIsNotPostedAgain(): void
    {
        $line = 'Review cycles used up (7 of 7); handed over to the Maintainer';
        $this->claimCycles(self::HEAD, 7);
        $this->github->commentedBefore('**Review by Intakt** (head abcdef012345) '.$line."\n\n".$this->marker());
        $this->github->standingStatuses = [['state' => 'error', 'context' => 'intakt/review', 'description' => $line]];

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([], $this->github->writes);
    }

    public function testAfterTheUpgradeAClaimBackAtTheFirstLimitGetsACommentStatingItThoughThePreviousReleasesCommentStatesTheNewer(): void
    {
        $line = 'Review cycles used up (7 of 7); handed over to the Maintainer';
        $this->claimCycles(self::HEAD, 7);
        $this->github->commentedBefore('**Review by Intakt** (head abcdef012345) '.$line."\n\n".$this->marker());
        $this->github->standingStatuses = [['state' => 'error', 'context' => 'intakt/review', 'description' => $line]];
        $this->claimCycles(self::HEAD, 4);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([
            [self::COMMENT, ['body' => '**Review by Intakt** (head abcdef012345) '.self::LINE."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => self::LINE]],
        ], $this->github->writes);
    }

    public function testANewerMissedCiHandOverOfTheSameHeadSuppressesTheQueuedCycleAnswer(): void
    {
        $this->claimMissedCi('alpha', self::PULL, self::HEAD);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[], ['info']], [$this->github->writes, array_column($this->log->cleanLogs(), 0)]);
    }

    public function testAMissedCiHandOverOfAnotherHeadProjectOrChangeLeavesTheCycleAnswer(): void
    {
        $this->claimMissedCi('alpha', self::PULL, self::OTHER_HEAD);
        $this->claimMissedCi('beta', self::PULL, self::HEAD);
        $this->claimMissedCi('alpha', 'https://github.com/acme/widgets/pull/8', self::HEAD);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], $this->github->stored);
    }

    public function testACycleHandOverRecordedAfterAMissedCiOneIsPublishedWithItsOwnLimit(): void
    {
        $this->claimMissedCi('alpha', self::PULL, self::HEAD);
        $this->claimCycles(self::HEAD, 5);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame('Review cycles used up (5 of 5); handed over to the Maintainer', $this->github->writes[1][1]['description'] ?? null);
    }

    public function testAClaimNamingThePullRequestInAnotherSpellingIsTheSameChange(): void
    {
        $this->claimMissedCi('alpha', 'https://github.com/Acme/Widgets/pull/7/', self::HEAD);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[], ['info']], [$this->github->writes, array_column($this->log->cleanLogs(), 0)]);
    }

    public function testAHeadWithNoRecordedHandOverGetsNoWrite(): void
    {
        $this->claims = new InMemoryLedger();
        $this->ledger = $this->claims;

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[], ['info']], [$this->github->writes, array_column($this->log->cleanLogs(), 0)]);
    }

    public function testAnOlderClaimWithoutALimitIsPublishedWithTheLimitVerifiedForItThoughMoreCyclesWereCompleted(): void
    {
        $this->ledger = $this->legacyClaim();
        $this->verified = [self::LEGACY_CLAIM => 4];

        $this->handler(['alpha' => 'reviewer-for-loop'])(new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 7));

        self::assertSame([[self::COMMENT, self::STATUS], self::LINE], [$this->github->stored, $this->github->writes[1][1]['description'] ?? null]);
    }

    public function testAnOlderClaimWithoutAVerifiedLimitWritesNothingAndNamesTheClaimTheOperatorMustConfirm(): void
    {
        $this->ledger = $this->legacyClaim();
        $this->verified = ['0193c2a1-7b4e-7d10-9a51-3f0c2b8e4d62' => 4];

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        $logs = $this->log->cleanLogs();
        $contexts = array_column($logs, 2);
        self::assertSame([[], ['warning'], [self::LEGACY_CLAIM], ['2026-12-01T09:30:00+00:00']], [$this->github->writes, array_column($logs, 0), array_column($contexts, 'event'), array_column($contexts, 'handed_over_at')]);
    }

    public function testAVerifiedLimitWrittenAsAQuotedNumberWritesNothingAndAsksForANumber(): void
    {
        $this->ledger = $this->legacyClaim();
        $this->verified = [self::LEGACY_CLAIM => '4'];

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        $logs = $this->log->cleanLogs();
        self::assertSame([[], ['warning'], [self::LEGACY_CLAIM], ['The limit confirmed for the hand-over {event} of {head} under intakt.review.verified_cycle_limits is not a whole number of at least 1, so nothing is published for it. A corrected limit (the one in force at {handed_over_at}, a number without quotes) is published by the next pass over the open change.']], [$this->github->writes, array_column($logs, 0), array_column(array_column($logs, 2), 'event'), array_column($logs, 1)]);
    }

    public function testClaimsAtFiveThenSevenAfterAnOlderClaimWithoutAKnownLimitEachGetACommentStatingTheirLimitBeforeTheirStatus(): void
    {
        $five = ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'cause' => 'review_cycles', 'cycles' => 5, 'limit' => 5];
        $this->ledger = $this->legacyClaim($five);
        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());
        $this->ledger = $this->legacyClaim($five, [...$five, 'cycles' => 7, 'limit' => 7]);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        $comment = static fn (int $limit): string => sprintf('**Review by Intakt** (head abcdef012345) Review cycles used up (%1$d of %1$d); handed over to the Maintainer', $limit);
        self::assertSame([
            [self::COMMENT, ['body' => $comment(5)."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Review cycles used up (5 of 5); handed over to the Maintainer']],
            [self::COMMENT, ['body' => $comment(7)."\n\n".$this->marker()]],
            [self::STATUS, ['state' => 'error', 'context' => 'intakt/review', 'description' => 'Review cycles used up (7 of 7); handed over to the Maintainer']],
        ], $this->github->writes);
    }

    public function testAVerifiedLimitOfZeroWritesNothing(): void
    {
        $this->ledger = $this->legacyClaim();
        $this->verified = [self::LEGACY_CLAIM => 0];

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([[], ['warning']], [$this->github->writes, array_column($this->log->cleanLogs(), 0)]);
    }

    public function testAVerifiedLimitOfOneIsPublished(): void
    {
        $this->ledger = $this->legacyClaim();
        $this->verified = [self::LEGACY_CLAIM => 1];

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame('Review cycles used up (1 of 1); handed over to the Maintainer', $this->github->writes[1][1]['description'] ?? null);
    }

    public function testAClaimWhoseRecordedLimitIsNotPositiveWritesNothingAndDoesNotPointAtTheVerifiedLimits(): void
    {
        $this->claimCycles(self::HEAD, 0);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        $logs = $this->log->cleanLogs();
        self::assertSame([[], ['warning'], ['The hand-over {event} of {head} recorded a review cycle limit that is not a whole number of at least 1, so it is not published and no confirmed limit replaces a recorded one.']], [$this->github->writes, array_column($logs, 0), array_column($logs, 1)]);
    }

    public function testTheClaimIsReadWhileTheChangesPublicationLockIsHeld(): void
    {
        $lockFreeDuringRead = null;
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback(function () use (&$lockFreeDuringRead): RecordedEvents {
            $lockFreeDuringRead = new ChangePublications($this->locks)->tryToHold('alpha', self::PULL) instanceof LockInterface;

            return new RecordedEvents([]);
        });
        $this->ledger = $ledger;

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([false, ['info']], [$lockFreeDuringRead, array_column($this->log->cleanLogs(), 0)]);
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
        $ledger->method('readOfKindsMentioning')->willReturnCallback(fn (Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents => [LedgerEventKind::ChangeHandedToIntakt] === $kinds
            ? new RecordedEvents([new RecordedEvent(Uuid::v7(), $handedOver, new DateTimeImmutable('2026-12-18T10:00:00Z'))])
            : $this->claims->readOfKindsMentioning($texts, ...$kinds));
        $this->ledger = $ledger;

        $this->handler([])($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testAHeadOfALocalBranchIsLoggedAndPublishesNothing(): void
    {
        $this->record(LedgerEventKind::ReviewCyclesHandedOver, ['project' => 'alpha', 'change' => 'feature/widgets', 'head' => self::HEAD, 'cause' => 'review_cycles', 'cycles' => 4, 'limit' => 4]);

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

    public function testAHeadThatMovedAfterTheHandOverWasFoundGetsNeitherCommentNorStatus(): void
    {
        $this->github->pullHead = self::OTHER_HEAD;

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([], $this->github->writes);
    }

    public function testAChangeClosedAfterTheHandOverWasFoundGetsNeitherCommentNorStatus(): void
    {
        $this->github->pullState = 'closed';

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([], $this->github->writes);
    }

    // Two months on, because the in-memory ledger records every hand-over on 2026-11-28 and the fixture's clock starts a month before.
    public function testAVerdictPublishedAfterTheHandOverStopsItsPublication(): void
    {
        $this->rounds->clock->modify('+60 days');
        $this->rounds->publishedAtHead(self::PULL, self::HEAD);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([], $this->github->writes);
        self::assertContains('A verdict of {head} was published after its hand-over at the review cycle limit, so the hand-over is not published.', array_column($this->log->cleanLogs(), 1));
    }

    // At the fixture's clock, because it starts a month before the in-memory ledger's hand-over, so this verdict is an earlier one.
    public function testAVerdictPublishedBeforeTheHandOverLeavesItsPublication(): void
    {
        $this->rounds->publishedAtHead(self::PULL, self::HEAD);

        $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());

        self::assertSame([self::COMMENT, self::STATUS], array_column($this->github->writes, 0));
    }

    public function testAPullRequestAnswerWithoutACommitHashOfItsHeadFailsTheDeliveryForARetry(): void
    {
        $this->github->pullHead = 'not-a-commit';

        $this->expectException(ForgeWriteFailed::class);
        try {
            $this->handler(['alpha' => 'reviewer-for-loop'])($this->handOver());
        } finally {
            self::assertSame([], $this->github->writes);
        }
    }

    // A claim at 4 for every test, because each delivery publishes only what the ledger holds for its head; an empty store of rounds, so no verdict stands after the hand-over unless a test publishes one.
    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->claims = new InMemoryLedger();
        $this->ledger = $this->claims;
        $this->log = new BufferingLogger();
        $this->rounds = new RoundFixture(self::getContainer());
        $this->github->pullHead = self::HEAD;
        $this->claimCycles(self::HEAD, 4);
    }

    /**
     * @param array<string, string> $modes
     */
    private function handler(array $modes): PublishReviewCyclesHandOverHandler
    {
        $published = new PublishedReviews(new ConfiguredProjectModes($modes), new HandedOverChanges($this->ledger));

        return new PublishReviewCyclesHandOverHandler($published, $this->github->forge(), new ChangePublications($this->locks), new ReviewCycleHandOvers($this->ledger, $this->rounds->transactions(), $this->log, $this->verified), new ReviewCycleAnswer(), $this->log);
    }

    private function handOver(): PublishReviewCyclesHandOver
    {
        return new PublishReviewCyclesHandOver('alpha', self::PULL, self::HEAD, 4);
    }

    private function claimCycles(string $head, int $limit): void
    {
        $this->record(LedgerEventKind::ReviewCyclesHandedOver, ['project' => 'alpha', 'change' => self::PULL, 'head' => $head, 'cause' => 'review_cycles', 'cycles' => $limit, 'limit' => $limit]);
    }

    private function claimMissedCi(string $project, string $change, string $head): void
    {
        $this->record(LedgerEventKind::CiStartHandedOver, ['project' => $project, 'change' => $change, 'head' => $head, 'cause' => 'never_started']);
    }

    /**
     * @param array<string, int|string> $payload
     */
    private function record(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->claims->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), (string) $payload['project']))->succeeded());
    }

    // A stub with a fixed id, because the in-memory ledger gives a mentioning read a new id each time and the verified limits are keyed by the event's id; later claims, when given, follow it.
    /**
     * @param array<string, int|string> ...$later
     */
    private function legacyClaim(array ...$later): Ledger
    {
        $payload = ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, 'cause' => 'review_cycles', 'cycles' => 6];
        $claims = [new RecordedEvent(Uuid::fromString(self::LEGACY_CLAIM), new LedgerEvent(LedgerEventKind::ReviewCyclesHandedOver, json_encode($payload, JSON_THROW_ON_ERROR), 'alpha'), new DateTimeImmutable('2026-12-01T09:30:00Z'))];
        foreach ($later as $claim) {
            $claims[] = new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::ReviewCyclesHandedOver, json_encode($claim, JSON_THROW_ON_ERROR), 'alpha'), new DateTimeImmutable('2026-12-18T09:30:00Z'));
        }
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback(static fn (Mentions $texts, LedgerEventKind ...$kinds): RecordedEvents => new RecordedEvents(in_array(LedgerEventKind::ReviewCyclesHandedOver, $kinds, true) ? $claims : []));

        return $ledger;
    }

    // The previous release's marker too, because the token names the head alone, so a comment it posted is found after the upgrade when it states the limit to publish.
    private function marker(): string
    {
        return sprintf(GitHubForge::VERDICT_MARKER, 'review-cycles-'.hash('sha256', json_encode(['alpha', self::PULL, self::HEAD], JSON_THROW_ON_ERROR)));
    }
}
