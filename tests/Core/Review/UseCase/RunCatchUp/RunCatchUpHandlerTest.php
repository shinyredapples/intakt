<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunCatchUp;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountChoice;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\CatchUpRunRequested;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\FailedCatchUp;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FollowUpNote;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Substitution;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\Infrastructure\HeadClones;
use Intakt\Core\Review\Infrastructure\LandedChange;
use Intakt\Core\Review\Infrastructure\LandedChanges;
use Intakt\Core\Review\Infrastructure\LandedRepository;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Core\Review\Infrastructure\StoredRoundStalls;
use Intakt\Core\Review\UseCase\ReviewChange\UpperWait;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpAttempt;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpHandOvers;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpHistory;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpReview;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpTasks;
use Intakt\Core\Review\UseCase\RunCatchUp\DueCatchUps;
use Intakt\Core\Review\UseCase\RunCatchUp\GivenUpCatchUps;
use Intakt\Core\Review\UseCase\RunCatchUp\LiveReviewDemand;
use Intakt\Core\Review\UseCase\RunCatchUp\ReviewerRoom;
use Intakt\Core\Review\UseCase\RunCatchUp\RunCatchUpHandler;
use Intakt\Core\Review\UseCase\RunCatchUp\UnfiledCatchUpTasks;
use Intakt\Core\Review\UseCase\RunReviewRound\JobReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\Review\UseCase\ServeReviewTools\ReviewCredential;
use Intakt\Core\Review\UseCase\ServeReviewTools\ReviewedRepository;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Infrastructure\LedgerNotices;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Job\MismatchedReviewProxy;
use Intakt\Tests\Core\Job\ReadyReviewProxy;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Plugin\Notifier\ScriptedNotifier;
use Intakt\Tests\Support\KernelTestCase;
use Mcp\Exception\ToolCallException;
use Override;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Uid\Uuid;
use Throwable;

// Real git, rounds and ledger with a scripted vendor, because which change the reviewer is given is decided by the mirror and the ledger together.
#[Group('persistence')]
#[CoversClass(RunCatchUpHandler::class)]
#[CoversClass(CatchUpAttempt::class)]
#[CoversClass(AccountChoice::class)]
#[CoversClass(CatchUpReview::class)]
#[CoversClass(DueCatchUps::class)]
#[CoversClass(CatchUpHistory::class)]
#[CoversClass(CatchUpHandOvers::class)]
#[CoversClass(GivenUpCatchUps::class)]
#[CoversClass(FailedCatchUp::class)]
#[CoversClass(CatchUpRunRequested::class)]
#[UsesClass(UnfiledCatchUpTasks::class)]
#[UsesClass(LedgerNotices::class)]
#[CoversClass(LiveReviewDemand::class)]
#[CoversClass(ReviewerRoom::class)]
#[CoversClass(LandedChanges::class)]
#[CoversClass(LandedChange::class)]
#[CoversClass(HeadClones::class)]
#[CoversClass(CatchUpEnded::class)]
#[CoversClass(RoundLedger::class)]
#[CoversClass(JobReviews::class)]
#[CoversClass(ReviewedRepository::class)]
#[CoversClass(ReviewLaneHeads::class)]
final class RunCatchUpHandlerTest extends KernelTestCase
{
    private const string STRONG_MODEL = 'strong-model';

    private RoundFixture $fixture;

    private MergeScenario $git;

    private LockFactory $locks;

    private ScriptedNotifier $phone;

    // The ledger the notices are recorded in, because a test refuses the record there.
    private KindRefusingLedger $notices;

    private string $main;

    private string $landed;

    /** @var list<ReviewRequest> */
    private array $asked = [];

    private Provider $mapped = Provider::Anthropic;

    /** @var array<string, int> */
    private array $waits = [];

    // By the account a call may not go to, because a retry waits for the others alone.
    /** @var array<string, int> */
    private array $waitsBeside = [];

    // One for each call in turn, because the scripted vendor stands in for the account choice; the last one is kept.
    /** @var non-empty-list<string> */
    private array $accounts = [Account::DEFAULT];

    /** @var list<Throwable> */
    private array $unprepared = [];

    private ?HeadClones $clones = null;

    private ?string $left = null;

    private ?string $engine = null;

    private ReviewProxy $proxy;

    /** @var Closure(ReviewRequest): Verdict */
    private Closure $answer;

    public function testTheReturningReviewerReadsTheTaskAndTheChangeAsItMergedThroughItsOwnToolsAndItsAnswerIsRecorded(): void
    {
        $due = $this->due('older');
        $this->git->commitOn('main', 'later.txt', "main moved on\n");
        $this->git->fetchIntoTheMirror('main');
        $read = '';
        $this->answer = function (ReviewRequest $request) use (&$read): Verdict {
            $read = $this->readAs($request->conversation->reads());

            return new Verdict(Decision::Approve, [], [], [new FollowUpNote('Name the constant.')]);
        };

        $this->worker()();

        $request = $this->asked[0];
        self::assertSame([RoundFixture::TASK, [], 'Look at older.'], [$request->brief->change->task, $request->brief->open, $request->conversation->rolePrompt]);
        self::assertStringContainsString("+++ b/src/Thing.php\n", $request->brief->change->diff);
        self::assertStringNotContainsString('later.txt', $request->brief->change->diff);
        self::assertStringContainsString('return 1;', $read);
        self::assertSame([Substitution::NotYet, null, null], [$request->substitution, $request->conversation->round, $request->job]);
        self::assertSame([[
            'round' => $due->round,
            'reviewer' => $due->reviewer,
            'run' => $request->conversation->catchUp?->toRfc4122(),
            'decision' => 'approve',
            'findings' => [],
            'follow_ups' => [['text' => 'Name the constant.']],
            'account' => 'anthropic.default',
        ]], $this->results());
        $this->expectException(ToolCallException::class);
        $this->readAs($request->conversation->reads());
    }

    public function testACatchUpWaitsWhileItsOwnModelHasNoRoomAndRunsOnceWhenRoomReturns(): void
    {
        $this->due('older');
        $this->waits = [RoundFixture::MODEL => 300];
        $this->worker()();
        self::assertSame([[], []], [$this->asked, $this->results()]);

        $this->waits = [];
        $this->worker()();
        $this->worker()();

        self::assertSame(['Look at older.'], $this->order());
    }

    public function testSensitiveMergesRunFirstThenTheOldestLandingOnePerMessage(): void
    {
        $this->due('newer');
        $this->due('older');
        $this->due('sensitive');

        $this->worker()();
        self::assertSame(['Look at sensitive.'], $this->order());
        $this->worker()();
        $this->worker()();

        self::assertSame(['Look at sensitive.', 'Look at older.', 'Look at newer.'], $this->order());
    }

    public function testALiveHeadWaitingForTheReviewersModelGoesFirstWhileACatchUpOnAnotherModelRuns(): void
    {
        $this->due('older');
        $this->due('newer', Tier::Strong);
        $this->fixture->startFor('live', $this->fixture->bus, 1);

        $this->worker()();
        $this->worker()();

        self::assertSame(['Look at newer.'], $this->order());
    }

    public function testAHeadInTheReviewLaneWhoseCiFinishedGoesFirstUntilItIsHandedOver(): void
    {
        $this->due('older');
        $lane = new ReviewLaneHeads($this->fixture->entities);
        $lane->queue(new PushedHead('alpha', new ChangeId('8'), new CommitId($this->landed)), $this->fixture->clock->now());
        self::assertFalse($lane->waitIn('alpha'));
        $connection = $this->fixture->entities->getConnection();

        $connection->executeStatement("UPDATE review_lane_head SET ci_finished_at = '2026-10-30 11:00:00'");
        $this->worker()();
        self::assertSame([], $this->order());

        $connection->executeStatement("UPDATE review_lane_head SET handed_over_at = '2026-10-30 11:30:00'");
        $this->worker()();
        self::assertSame(['Look at older.'], $this->order());
    }

    // The second worker enters inside the first one's call, because only then are both past the point where each could have read the queue.
    public function testASecondWorkerThatEntersDuringAReviewStartsNoneAlsoWithAnotherOneDue(): void
    {
        $this->due('older');
        $this->due('newer');
        $during = [];
        $this->answer = function () use (&$during): Verdict {
            $this->answer = $this->approving();
            $this->worker()();
            $during = $this->order();

            return new Verdict(Decision::Approve, [], [], []);
        };

        $this->worker()();

        self::assertSame(['Look at older.'], $during);
        self::assertCount(1, $this->results());
        $this->worker()();
        self::assertSame(['Look at older.', 'Look at newer.'], $this->order());
    }

    #[TestWith([Decision::Approve])]
    #[TestWith([Decision::Changes])]
    public function testAVerdictClosesTheCatchUp(Decision $decision): void
    {
        $this->due('older');
        $findings = Decision::Approve === $decision ? [] : [new Finding('A', Severity::P2, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Developer, false, null, null)];
        $this->answer = static fn (): Verdict => new Verdict($decision, $findings, [], []);

        $this->worker()();
        $this->worker()();

        self::assertCount(1, $this->asked);
        self::assertSame([$decision->value], array_column($this->results(), 'decision'));
    }

    /**
     * @return iterable<string, array{Verdict|Throwable, ?string, ?string}>
     */
    public static function endsWithoutAReview(): iterable
    {
        yield 'a review Intakt blocked' => [Verdict::noTools(), 'blocked', Verdict::noTools()->blockedReason()];
        yield 'an answer cut before its result' => [Verdict::incompleteStream('cut', new Evidence('stream', 'cut')), 'blocked', Verdict::incompleteStream('cut', new Evidence('stream', 'cut'))->blockedReason()];
        yield 'an unreadable answer' => [VerdictUnreadable::becauseKeySafe('it held no verdict.'), null, VerdictUnreadable::becauseKeySafe('it held no verdict.')->keySafeInWords()];
        yield 'a crash, by its class alone' => [new RuntimeException('a message that may hold a key'), null, RuntimeException::class];
    }

    #[DataProvider('endsWithoutAReview')]
    public function testAReviewWithoutAVerdictRunsOnceMoreBesideTheAccountItFailedOnAndNeverAThirdTime(Verdict|Throwable $end, ?string $decision, ?string $reason): void
    {
        $this->due('older');
        $this->accounts = [Account::DEFAULT, 'team'];
        $this->answer = static fn (): Verdict => $end instanceof Throwable ? throw $end : $end;

        $this->worker()();
        $this->worker()();
        $this->worker()();

        self::assertSame([null, 'anthropic.default'], $this->refusedAccounts());
        self::assertSame([[$decision, $reason, 'anthropic.default'], [$decision, $reason, 'anthropic.team']], array_map(static fn (array $row): array => [$row['decision'] ?? null, $row['reason'] ?? null, $row['account'] ?? null], $this->results()));
        self::assertCount(2, array_unique(array_column($this->results(), 'run'), SORT_REGULAR));
    }

    // Asked of a hand-over made anew each time, because the Maintainer's process is never the worker's and only the stored rows can tell it.
    public function testACatchUpWhoseRetryFailedTooIsHandedOverOnceAndStaysThereWhileMessagesPass(): void
    {
        $due = $this->due('older');
        $this->answer = static fn (): never => throw VerdictUnreadable::becauseKeySafe('it held no verdict.');
        $this->worker()();
        self::assertSame([], $this->handOvers()->handedOver());

        $this->worker()();
        $this->worker()();

        self::assertEquals([new FailedCatchUp($due->project, $due->change, 'older', $this->lastRun(), VerdictUnreadable::becauseKeySafe('it held no verdict.')->keySafeInWords())], $this->handOvers()->handedOver());
        self::assertCount(2, $this->asked);
        self::assertSame([], $this->phone->pushed);
    }

    public function testARunTheMaintainerAskedForMayUseAnyAccountAndItsApprovalClosesTheCatchUpWithoutANotice(): void
    {
        $this->due('older');
        $this->accounts = [Account::DEFAULT, 'team', 'team'];
        $this->failTwice();

        self::assertTrue($this->handOvers()->requestRunAfter($this->lastRun()));
        self::assertSame([], $this->handOvers()->handedOver());
        $this->answer = $this->approving();
        $this->worker()();
        $this->worker()();

        self::assertSame([null, 'anthropic.default', null], $this->refusedAccounts());
        self::assertSame([null, null, 'approve'], array_map(static fn (array $row): mixed => $row['decision'] ?? null, $this->results()));
        self::assertSame([], $this->handOvers()->handedOver());
        self::assertSame([], $this->phone->pushed);
    }

    #[DataProvider('endsWithoutAReview')]
    public function testAThirdFailureGivesTheCatchUpUpWithOneOwnerNoticeAndNoFourthRun(Verdict|Throwable $end, ?string $decision, ?string $reason): void
    {
        $due = $this->due('older');
        $this->answer = static fn (): Verdict => $end instanceof Throwable ? throw $end : $end;
        $this->worker()();
        $this->worker()();
        self::assertTrue($this->handOvers()->requestRunAfter($this->lastRun()));

        $this->worker()();
        self::assertSame([], $this->phone->pushed);
        $this->worker()();
        $this->worker()();

        self::assertCount(3, array_unique(array_column($this->results(), 'run'), SORT_REGULAR));
        self::assertSame(array_fill(0, 3, [$decision, $reason]), array_map(static fn (array $row): array => [$row['decision'] ?? null, $row['reason'] ?? null], $this->results()));
        self::assertSame([], $this->handOvers()->handedOver());
        self::assertFalse($this->handOvers()->requestRunAfter($this->lastRun()));
        self::assertEquals([new Notice(NoticeKind::Owner, $due->project, 'older', 'catch_up_given_up '.$due->reviewer, 'The catch-up review of merged pull request older of alpha by older failed three times and is given up; the merge stands: older')], $this->phone->pushed);
        self::assertCount(3, $this->asked);
    }

    // Refused before the push, because a worker that died after it recorded the last failure leaves the same rows: three failures and no attempt at a notice.
    public function testANoticeTheLastWorkerDidNotSendIsSentByTheNextMessageAndOnlyOnce(): void
    {
        $this->due('older');
        $this->giveUp();
        $this->notices->refused = LedgerEventKind::NoticeSending;
        $this->worker()();
        self::assertSame([], $this->phone->pushed);

        $this->notices->refused = null;
        $this->worker()();
        $this->worker()();

        self::assertCount(1, $this->phone->pushed);
        self::assertCount(3, $this->asked);
        self::assertCount(1, iterator_to_array($this->fixture->ledger()->readOfKind(LedgerEventKind::NoticeDelivered), false));
    }

    public function testAnOwnerNoticeIsSentBeforeTheNextReviewStarts(): void
    {
        $this->due('older');
        $this->giveUp();
        $this->due('newer');
        $toldBefore = null;
        $this->answer = function () use (&$toldBefore): Verdict {
            $toldBefore = count($this->phone->pushed);

            return new Verdict(Decision::Approve, [], [], []);
        };

        $this->worker()();

        self::assertSame(1, $toldBefore);
    }

    public function testARunTheMaintainerAskedForWaitsForRoomAndBehindALiveHeadWithoutUsingItsAttempt(): void
    {
        $this->due('older');
        $this->failTwice();
        self::assertTrue($this->handOvers()->requestRunAfter($this->lastRun()));
        $this->answer = $this->approving();

        $this->waits = [RoundFixture::MODEL => 300];
        $this->worker()();
        $this->waits = [];
        $live = $this->fixture->startFor('live', $this->fixture->bus, 1);
        $this->worker()();
        self::assertCount(2, $this->asked);
        self::assertCount(2, $this->results());

        // Bound by its type, because PostgreSQL keeps the id as a uuid and refuses the bytes the other engines store.
        $this->fixture->entities->getConnection()->executeStatement("UPDATE round_reviewer SET state = 'verdict' WHERE id = :id", ['id' => $this->fixture->round($live)->reviewers()[0]->id()], ['id' => UuidType::NAME]);
        $this->worker()();
        self::assertSame([null, null, 'approve'], array_map(static fn (array $row): mixed => $row['decision'] ?? null, $this->results()));
    }

    // The second worker enters inside the call, because only then are both past the read that found the request.
    public function testASecondWorkerThatEntersDuringARunTheMaintainerAskedForStartsNoOther(): void
    {
        $this->due('older');
        $this->failTwice();
        self::assertTrue($this->handOvers()->requestRunAfter($this->lastRun()));
        $this->answer = function (): Verdict {
            $this->answer = $this->approving();
            $this->worker()();

            return Verdict::noTools();
        };

        $this->worker()();
        $this->worker()();

        self::assertCount(3, $this->asked);
        self::assertCount(3, $this->results());
    }

    /**
     * @return iterable<string, array{list<int>, int}>
     */
    public static function requestsBesideTheStandingHandOver(): iterable
    {
        yield 'one for the failed retry, stored twice' => [[1, 1], 1];
        yield 'one for the first run, which the retry already answered' => [[0], 0];
    }

    /**
     * @param list<int> $answered
     */
    #[DataProvider('requestsBesideTheStandingHandOver')]
    public function testOnlyARequestForTheFailedRetryAllowsARunAndNeverMoreThanOne(array $answered, int $runs): void
    {
        $due = $this->due('older');
        $this->failTwice();
        $failed = array_column($this->results(), 'run');
        foreach ($answered as $run) {
            self::assertIsString($failed[$run]);
            $this->fixture->recordingLedger()->catchUpRunRequested(new CatchUpRunRequested($due->round, $due->reviewer, $failed[$run]));
        }

        $this->worker()();
        $this->worker()();

        self::assertCount(2 + $runs, $this->asked);
    }

    public function testARequestThatNamesNoReadableRunLeavesTheHandOverStanding(): void
    {
        $due = $this->due('older');
        $this->failTwice();
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::CatchUpRunRequested, json_encode(['round' => $due->round, 'reviewer' => $due->reviewer], JSON_THROW_ON_ERROR), $due->round))->succeeded());

        $this->worker()();

        self::assertCount(2, $this->asked);
        self::assertCount(1, $this->handOvers()->handedOver());
    }

    public function testACatchUpWithARunThisReleaseCannotReadIsNeitherHandedOverNorGivenUp(): void
    {
        $due = $this->due('older');
        $this->failTwice();
        $payload = ['round' => $due->round, 'reviewer' => $due->reviewer, 'run' => '0193d3a4-0000-7000-8000-000000000001', 'findings' => [], 'follow_ups' => [], 'decision' => 'postponed'];
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::CatchUpEnded, json_encode($payload, JSON_THROW_ON_ERROR), $due->round))->succeeded());

        $this->worker()();

        self::assertSame([], $this->handOvers()->handedOver());
        self::assertSame([], $this->phone->pushed);
        self::assertCount(2, $this->asked);
    }

    public function testTwoReviewersOfOnePullRequestHaveAHandOverAndANoticeEach(): void
    {
        $first = $this->due('older');
        $second = $this->due('older');
        $this->answer = static fn (): never => throw new RuntimeException('no verdict');
        $this->pass(4);

        $handedOver = $this->handOvers()->handedOver();
        self::assertCount(2, $handedOver);
        self::assertTrue($this->handOvers()->requestRunAfter($handedOver[0]->failedRun));
        self::assertEquals([$handedOver[1]], $this->handOvers()->handedOver());
        self::assertTrue($this->handOvers()->requestRunAfter($handedOver[1]->failedRun));
        $this->pass(4);

        self::assertSame(['catch_up_given_up '.$first->reviewer, 'catch_up_given_up '.$second->reviewer], array_map(static fn (Notice $notice): string => $notice->state, $this->phone->pushed));
        self::assertCount(6, $this->asked);
    }

    public function testARetryThatFindsNoOtherAccountFreeWaitsWithoutCountingAsAnAttempt(): void
    {
        $this->due('older');
        $this->failOnce();
        $this->worker()();

        $this->waitsBeside = ['anthropic.default' => 300];
        $this->worker()();
        self::assertCount(1, $this->asked);
        self::assertCount(1, $this->results());

        $this->waitsBeside = [];
        $this->worker()();
        self::assertSame([null, 'approve'], array_map(static fn (array $row): mixed => $row['decision'] ?? null, $this->results()));
    }

    public function testARetryWhoseTierWasMappedToAnotherVendorWaitsUncountedUntilItIsMappedBack(): void
    {
        $this->due('older');
        $this->failOnce();
        $this->worker()();

        $this->mapped = Provider::OpenAi;
        $this->worker()();
        self::assertCount(1, $this->asked);
        self::assertCount(1, $this->results());

        $this->mapped = Provider::Anthropic;
        $this->worker()();
        self::assertSame([null, 'anthropic.default'], $this->refusedAccounts());
        self::assertSame([null, 'approve'], array_map(static fn (array $row): mixed => $row['decision'] ?? null, $this->results()));
    }

    public function testARetryWhoseVendorRefusesTheCallStaysOwed(): void
    {
        $this->due('older');
        $this->failOnce();
        $this->worker()();

        $this->answer = static fn (): never => throw VendorAccountBusy::at('main');
        $this->worker()();
        self::assertCount(1, $this->results());

        $this->answer = $this->approving();
        $this->worker()();
        self::assertSame([null, 'approve'], array_map(static fn (array $row): mixed => $row['decision'] ?? null, $this->results()));
    }

    public function testALiveHeadWaitingForTheReviewersModelGoesBeforeARetry(): void
    {
        $this->due('older');
        $this->failOnce();
        $this->worker()();
        $this->fixture->startFor('live', $this->fixture->bus, 1);

        $this->worker()();

        self::assertCount(1, $this->asked);
        self::assertCount(1, $this->results());
    }

    // The second worker enters inside the retry's call, because only then are both past the read that found the first failure.
    public function testASecondWorkerThatEntersDuringARetryStartsNoOther(): void
    {
        $this->due('older');
        $this->failOnce();
        $this->worker()();
        $this->answer = function (): Verdict {
            $this->answer = $this->approving();
            $this->worker()();

            return Verdict::noTools();
        };

        $this->worker()();
        $this->worker()();

        self::assertCount(2, $this->asked);
        self::assertCount(2, $this->results());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function rowsOfAnotherRelease(): iterable
    {
        yield 'a failure from before a row named its account' => [['findings' => [], 'follow_ups' => [], 'reason' => RuntimeException::class], 1];
        yield 'a decision this release does not know' => [['findings' => [], 'follow_ups' => [], 'decision' => 'postponed'], 0];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('rowsOfAnotherRelease')]
    public function testARunOfAnotherReleaseIsRetriedOnlyWhenItsRowShowsThatItFailed(array $row, int $retries): void
    {
        $due = $this->due('older');
        $payload = ['round' => $due->round, 'reviewer' => $due->reviewer, 'run' => '0193d3a4-0000-7000-8000-000000000001', ...$row];
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::CatchUpEnded, json_encode($payload, JSON_THROW_ON_ERROR), $due->round))->succeeded());

        $this->worker()();
        $this->worker()();

        self::assertCount($retries, $this->asked);
    }

    public function testASecretTheReviewerQuotesIsRedactedInTheRecordedAnswer(): void
    {
        $this->due('older');
        $quote = 'Sends Bearer abcdefgh12345678';
        $this->answer = static fn (): Verdict => new Verdict(Decision::Changes, [new Finding('A', Severity::P2, 'src/Thing.php', 3, null, $quote, FixableBy::Developer, false, null, null)], [], [new FollowUpNote($quote)]);

        $this->worker()();

        $recorded = json_encode($this->results(), JSON_THROW_ON_ERROR);
        self::assertSame(2, substr_count($recorded, '"text":"Sends [redacted]"'));
        self::assertStringNotContainsString('abcdefgh12345678', $recorded);
    }

    public function testACatchUpWhoseVendorRefusesTheCallStaysDue(): void
    {
        $this->due('older');
        $this->answer = static fn (): never => throw VendorAccountBusy::at('main');
        $this->worker()();
        self::assertSame([], $this->results());

        $this->answer = $this->approving();
        $this->worker()();

        self::assertCount(1, $this->results());
    }

    /**
     * @return iterable<string, array{Verdict|Throwable}>
     */
    public static function endsOfAReviewCutByAnOutage(): iterable
    {
        yield 'an unreadable answer' => [VerdictUnreadable::becauseKeySafe('it held no verdict.')];
        yield 'a failed review job' => [ReviewJobFailure::withoutCli(Provider::Anthropic)];
        yield 'a crash' => [new RuntimeException('connection reset')];
        yield 'an answer cut before its result' => [Verdict::incompleteStream('The answer ended early.', new Evidence('stream', 'cut'))];
    }

    #[DataProvider('endsOfAReviewCutByAnOutage')]
    public function testAReviewThatEndsWhileTheNetworkIsGoneRunsAgainOnceItIsBack(Verdict|Throwable $end): void
    {
        $this->due('older');
        $this->answer = function () use ($end): Verdict {
            $this->fixture->connectivity->answer = Reachability::Offline;

            return $end instanceof Throwable ? throw $end : $end;
        };
        $this->worker()();
        self::assertSame([], $this->results());

        $this->fixture->connectivity->answer = Reachability::Online;
        $this->answer = $this->approving();
        $this->worker()();

        self::assertSame(['approve'], array_column($this->results(), 'decision'));
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function failuresBeforeTheVendorIsAsked(): iterable
    {
        yield 'a locked database' => [new LockWaitTimeoutException(Exception::new(new PDOException('database is locked')), null)];
        yield 'a git call past its time limit' => [new ProcessTimedOutException(new Process(['git', 'diff']), ProcessTimedOutException::TYPE_GENERAL)];
        yield 'a full disk' => [new IOException('No space left on device.')];
        yield 'a mirror that cannot be read' => [BuildCheckoutFailed::because(new RuntimeException('no mirror'))];
    }

    #[DataProvider('failuresBeforeTheVendorIsAsked')]
    public function testACatchUpThatCouldNotBePreparedStaysDueAndLetsTheNextOneRun(Throwable $passing): void
    {
        $this->due('older');
        $this->due('newer');
        $this->unprepared = [$passing];

        $this->worker()();
        self::assertSame(['Look at newer.'], $this->order());
        self::assertCount(1, $this->results());

        $this->worker()();
        self::assertSame(['Look at newer.', 'Look at older.'], $this->order());
        self::assertCount(2, $this->results());
    }

    public function testALandingWhoseCommitNamesNoneFailsTwiceWithoutAskingAModelAndIsThenLeft(): void
    {
        $this->landed = 'no-commit';
        $this->due('older');

        $this->worker()();
        $this->worker()();
        $this->worker()();

        self::assertSame([], $this->asked);
        self::assertSame([CommitIdMalformed::class, CommitIdMalformed::class], array_column($this->results(), 'reason'));
        self::assertSame([], array_column($this->results(), 'account'));
    }

    public function testACloneThatCouldNotBeRemovedIsNoLongerReadWithTheRunsCredential(): void
    {
        $this->due('older');
        // The folder the application's review server reads, because its own service must refuse the credential.
        $folder = self::getContainer()->getParameter('kernel.project_dir').'/var/review-checkouts';
        $this->clones = new HeadClones(new class extends Filesystem {
            /**
             * @param string|iterable<mixed> $files
             */
            #[Override]
            public function remove(string|iterable $files): void
            {
                throw new IOException('The checkout is busy.');
            }
        }, $folder);
        $during = '';
        $this->answer = function (ReviewRequest $request) use (&$during): Verdict {
            $during = $this->readAs($request->conversation->reads());

            return new Verdict(Decision::Approve, [], [], []);
        };

        $this->worker()();

        self::assertStringContainsString('return 1;', $during);
        self::assertCount(1, $this->results());
        $this->left = $folder.'/landed-'.$this->asked[0]->conversation->reads()?->toRfc4122();
        self::assertFileExists($this->left.'/src/Thing.php');
        $this->expectException(ToolCallException::class);
        $this->readAs($this->asked[0]->conversation->reads());
    }

    public function testAnInstallWithAContainerEngineReviewsTheLandedCommitInAJob(): void
    {
        $this->engine = 'docker';
        $this->due('older');

        $this->worker()();

        self::assertSame($this->landed, $this->asked[0]->job?->head->hash);
    }

    public function testACatchUpStaysDueWhileTheEngineLacksTheReleasesProxyImageAndRunsOnceItIsBuilt(): void
    {
        $this->engine = 'docker';
        $mismatched = new MismatchedReviewProxy();
        $this->proxy = $mismatched->check();
        $this->due('older');

        $this->worker()();
        self::assertSame([[], []], [$this->asked, $this->results()]);
        self::assertCount(1, $mismatched->queued);

        $mismatched->runTheQueuedBuild();
        $this->worker()();

        self::assertSame(['Look at older.'], $this->order());
        self::assertCount(1, $this->results());
    }

    // The panel reaches only the API tier now, which must not matter, because the catch-up still owes its review on the tier of its reviewer.
    public function testOnlyACatchUpWhoseOwnTierRunsInAJobWaitsForTheProxyImage(): void
    {
        $this->engine = 'docker';
        $mismatched = new MismatchedReviewProxy();
        $this->proxy = $mismatched->check(MismatchedReviewProxy::tiersOfAnApiAndACli());
        $this->due('older', Tier::Strong);
        $this->due('newer');

        $this->worker()();
        $this->worker()();
        self::assertSame(['Look at newer.'], $this->order());

        $mismatched->runTheQueuedBuild();
        $this->worker()();

        self::assertSame(['Look at newer.', 'Look at older.'], $this->order());
    }

    protected function setUp(): void
    {
        $this->git = new MergeScenario();
        $this->main = $this->git->tipOf('main');
        $this->landed = $this->git->branch('feat/7', 'src/Thing.php', "<?php\n\nreturn 1;\n");
        $this->git->fetchIntoTheMirror('feat/7');
        self::bootKernel();
        $this->fixture = new RoundFixture(self::getContainer());
        $this->locks = new LockFactory(new InMemoryStore());
        $this->proxy = new ReadyReviewProxy();
        $this->phone = new ScriptedNotifier();
        $this->notices = new KindRefusingLedger($this->fixture->ledger());
        $this->answer = $this->approving();
    }

    protected function tearDown(): void
    {
        $this->git->remove();
        new Filesystem()->remove($this->left ?? []);
        parent::tearDown();
    }

    /**
     * @param 'newer'|'older'|'sensitive' $change
     */
    private function due(string $change, Tier $tier = Tier::Standard): CatchUpDue
    {
        $round = $this->fixture->startOnPanel(new Panel([$this->member($change, $tier)], QuorumPolicy::All), $change);
        $round->moveTo(RoundState::Judged->value);
        $this->fixture->entities->flush();
        // The sensitive one landed last, so only its path can put it first.
        $landedAt = match ($change) {
            'older' => new DateTimeImmutable('2026-10-28T10:00:00+00:00'),
            'newer' => new DateTimeImmutable('2026-10-29T10:00:00+00:00'),
            'sensitive' => new DateTimeImmutable('2026-10-30T10:00:00+00:00'),
        };
        $due = new CatchUpDue($round->id()->toRfc4122(), $round->reviewers()[0]->id()->toRfc4122(), $change, $tier, MergeScenario::PROJECT, $change, $this->landed, $this->main, $this->landed, $landedAt, 'sensitive' === $change);
        $this->fixture->recordingLedger()->catchUpDue($due);

        return $due;
    }

    /**
     * @param non-empty-string $role
     */
    private function member(string $role, Tier $tier): PanelReviewer
    {
        return new PanelReviewer(new ReviewerRole($role, 'Look at '.$role.'.'), new ReviewerModel($tier, Provider::Anthropic), 1);
    }

    // Through the application's review server service, because it is what decides which checkout a credential reads.
    private function readAs(?Uuid $id): string
    {
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        self::assertInstanceOf(TokenStorageInterface::class, $tokens);
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser((string) $id?->toRfc4122(), null, [ReviewCredential::REVIEWER_ROLE]), 'mcp_review', [ReviewCredential::REVIEWER_ROLE]));
        $repository = self::getContainer()->get(ReviewedRepository::class);
        self::assertInstanceOf(ReviewedRepository::class, $repository);

        return $repository->readFile('src/Thing.php');
    }

    // New for every message over the shared locks, because each worker of an install has its own handler.
    private function worker(): RunCatchUpHandler
    {
        $container = self::getContainer();
        $ledger = $this->fixture->ledger();
        $payloads = $this->fixture->ledgerPayloads();
        $rounds = $this->fixture->transactions();
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['standard' => ['provider' => $this->mapped->value, 'model' => RoundFixture::MODEL], 'strong' => ['provider' => 'anthropic', 'model' => self::STRONG_MODEL]]]], []);
        $tiers = self::createStub(TierInvoker::class);
        $tiers->method('hasUsableAccount')->willReturn(true);
        $tiers->method('secondsUntilFree')->willReturnCallback(fn (ResolvedModel $model, ?string $except = null): int => max($this->waits[$model->model] ?? 0, $this->waitsBeside[$except ?? ''] ?? 0));
        $mirrors = self::createStub(BuildCheckout::class);
        $mirrors->method('mirrorOf')->willReturnCallback(function (string $project): string {
            $failure = array_shift($this->unprepared);

            return $failure instanceof Throwable ? throw $failure : $this->git->mirrors()->pathOf($project);
        });
        $vendor = self::createStub(Vendor::class);
        $vendor->method('review')->willReturnCallback(function (string $project, Tier $tier, ReviewRequest $request): VendorReview {
            $request->accounts?->sentTo(new Account(Provider::Anthropic, $this->accounts[count($this->asked)] ?? array_last($this->accounts)));
            $this->asked[] = $request;

            return new VendorReview(($this->answer)($request));
        });
        $panels = self::createStub(Panels::class);
        $panels->method('reachableReviewers')->willReturn([$this->member('live', Tier::Standard)]);
        $jobs = new JobReviews(new ContainerEngine($this->engine), self::createStub(JobReviewer::class), $ledger, $payloads, self::createStub(AuthorTrust::class));

        return new RunCatchUpHandler(
            $this->locks,
            $this->fixture->guard(),
            new DueCatchUps($ledger, $payloads),
            new ReviewerRoom($resolver, $tiers),
            new LiveReviewDemand($this->fixture->entities, new StoredRoundStalls($this->fixture->entities, $this->fixture->clock, new UpperWait()), new ReviewLaneHeads($this->fixture->entities), $panels, $resolver),
            $this->proxy,
            new CatchUpReview($rounds, new LandedChanges($mirrors, $this->clones ?? $container->get(HeadClones::class), $this->fixture->log), $jobs, $vendor, $this->fixture->connectivity, $this->fixture->clock, $this->fixture->log),
            $rounds,
            $this->fixture->recordingLedger(),
            new CatchUpTasks(new DueCatchUps($ledger, $payloads), new LandedRepository(new WatchedRepositories([])), self::createStub(WorkSource::class), $this->fixture->recordingLedger(), $this->fixture->clock, $this->fixture->log),
            new UnfiledCatchUpTasks(new DueCatchUps($ledger, $payloads), new LedgerNotices($this->notices, $this->phone, $this->locks, $this->fixture->log)),
            new GivenUpCatchUps(new DueCatchUps($ledger, $payloads), new LedgerNotices($this->notices, $this->phone, $this->locks, $this->fixture->log)),
        );
    }

    private function handOvers(): CatchUpHandOvers
    {
        return new CatchUpHandOvers(new DueCatchUps($this->fixture->ledger(), $this->fixture->ledgerPayloads()), $this->fixture->recordingLedger(), $this->locks);
    }

    private function failTwice(): void
    {
        $this->answer = static fn (): never => throw new RuntimeException('no verdict');
        $this->pass(2);
    }

    private function giveUp(): void
    {
        $this->failTwice();
        self::assertTrue($this->handOvers()->requestRunAfter($this->lastRun()));
        $this->worker()();
    }

    private function pass(int $messages): void
    {
        for ($message = 0; $message < $messages; ++$message) {
            $this->worker()();
        }
    }

    private function lastRun(): string
    {
        $run = array_last($this->results())['run'] ?? null;
        self::assertIsString($run);

        return $run;
    }

    /**
     * @return list<array<mixed>>
     */
    private function results(): array
    {
        $results = [];
        foreach ($this->fixture->ledger()->readOfKind(LedgerEventKind::CatchUpEnded) as $recorded) {
            $row = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($row);
            $results[] = $row;
        }

        return $results;
    }

    /**
     * @return list<string>
     */
    private function order(): array
    {
        return array_map(static fn (ReviewRequest $request): string => $request->conversation->rolePrompt, $this->asked);
    }

    /**
     * @return list<?string>
     */
    private function refusedAccounts(): array
    {
        return array_map(static fn (ReviewRequest $request): ?string => $request->accounts?->except, $this->asked);
    }

    private function failOnce(): void
    {
        $this->answer = function (): never {
            $this->answer = $this->approving();

            throw new RuntimeException('no verdict');
        };
    }

    /**
     * @return Closure(ReviewRequest): Verdict
     */
    private function approving(): Closure
    {
        return static fn (): Verdict => new Verdict(Decision::Approve, [], [], []);
    }
}
