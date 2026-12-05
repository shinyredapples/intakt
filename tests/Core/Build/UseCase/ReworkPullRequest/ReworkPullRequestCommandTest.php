<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use DateTimeImmutable;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Core\Build\UseCase\ReworkPullRequest\DecideRework;
use Intakt\Core\Build\UseCase\ReworkPullRequest\OpenedByThisInstall;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkDecision;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkNotDecided;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkPullRequestCommand;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRequest;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRuns;
use Intakt\Core\Build\UseCase\ReworkPullRequest\SentBackHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\Forge\Contract\Opening;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(ReworkPullRequestCommand::class)]
#[CoversClass(DecideRework::class)]
#[CoversClass(OpenedByThisInstall::class)]
#[CoversClass(SentBackHead::class)]
#[CoversClass(ReworkRuns::class)]
#[CoversClass(ReworkRequest::class)]
#[CoversClass(ReworkDecision::class)]
#[CoversClass(ReworkRefusal::class)]
#[CoversClass(ReworkNotDecided::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(OpenChange::class)]
#[UsesClass(OpenChangeListing::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
// On the install's SQLite ledger, so each decision and opening is read back as the next run of the command reads it.
final class ReworkPullRequestCommandTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OTHER_HEAD = 'cccccccccccccccccccccccccccccccccccccccc';

    private Ledger $ledger;
    private Ledger $runsLedger;
    private LockFactory $locks;

    /** @var list<OpenChange> */
    private array $open = [];

    /** @var list<CiRun> */
    private array $runs = [];

    private ?CommitId $answeredHead = null;

    /** @var ?list<OpenChange> */
    private ?array $openAfterCiRead = null;

    private bool $changesAsked = false;

    private bool $forgeFails = false;

    public function testAPullRequestOfAnotherAuthorIsRefusedWithItsReason(): void
    {
        $this->listRedPullRequest();
        $this->opened(self::PULL, Opening::Updated);

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework refused (not_opened_by_intakt): this install did not open pull request 7\n", $tester->getDisplay());
        self::assertSame([[LedgerEventKind::ReworkRefused, 'not_opened_by_intakt']], $this->recorded());
    }

    public function testAPullRequestOfTheSharedAppThisInstallOnlyUpdatedIsRefused(): void
    {
        $this->listRedPullRequest();
        $this->opened(self::PULL, Opening::UpdatedOwn);

        self::assertSame("rework refused (not_opened_by_intakt): this install did not open pull request 7\n", $this->rework()->getDisplay());
    }

    public function testAPullRequestThisInstallCreatedAndLaterUpdatedIsStillAccepted(): void
    {
        $this->listRedPullRequest();
        $this->opened(self::PULL, Opening::Created);
        $this->opened(self::PULL, Opening::UpdatedOwn);

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testAPullRequestThisInstallRecordedNoOpeningOfIsRefusedThoughTheForgeListsIt(): void
    {
        $this->listRedPullRequest();

        self::assertSame("rework refused (not_opened_by_intakt): this install did not open pull request 7\n", $this->rework()->getDisplay());
    }

    public function testAnOpeningRecordedForAnotherProjectDoesNotMakeThePullRequestThisProjects(): void
    {
        $this->listRedPullRequest();
        $this->opened(self::PULL, Opening::Created, 'beta');

        self::assertSame("rework refused (not_opened_by_intakt): this install did not open pull request 7\n", $this->rework()->getDisplay());
    }

    public function testAHeadWithGreenCiAndNoReviewAskingForChangesIsRefusedWithItsReason(): void
    {
        $this->openedHere();
        $this->runs = [$this->ciRun('ci', CiRunState::Succeeded, 0)];

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework refused (nothing_to_rework): the current head of pull request 7 has no red CI run and no review asking for changes\n", $tester->getDisplay());
        self::assertSame([[LedgerEventKind::ReworkRefused, 'nothing_to_rework']], $this->recorded());
    }

    public function testAPullRequestThatIsNotOpenIsRefusedWithItsReason(): void
    {
        $this->open = [$this->change('https://github.com/acme/widgets/pull/70', self::HEAD)];
        $this->runs = [$this->ciRun('ci', CiRunState::Failed, 0)];

        $tester = $this->rework();

        self::assertSame("rework refused (not_open): pull request 7 is not open\n", $tester->getDisplay());
        self::assertSame([[LedgerEventKind::ReworkRefused, 'not_open']], $this->recorded());
    }

    public function testAHeadWithARedCiRunIsAcceptedAsTheFirstRun(): void
    {
        $this->openedHere();

        $tester = $this->rework();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame("rework accepted: run 1 of 3\n", $tester->getDisplay());
        self::assertSame([[LedgerEventKind::ReworkAccepted, '1']], $this->recorded());
        self::assertSame(['acme', '7', self::PULL, self::HEAD], $this->fieldsOfLastRow('project', 'number', 'change', 'head'));
    }

    public function testAHeadWhoseReviewAsksForChangesIsAccepted(): void
    {
        $this->openedHere();
        $this->runs = [$this->ciRun('ci', CiRunState::Succeeded, 0)];
        $this->changesAsked = true;

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testAFailedRunThatARerunOfTheSameWorkflowPassedIsNoRedCi(): void
    {
        $this->openedHere();
        $this->runs = [$this->ciRun('ci', CiRunState::Failed, 0), $this->ciRun('ci', CiRunState::Succeeded, 60)];

        self::assertSame("rework refused (nothing_to_rework): the current head of pull request 7 has no red CI run and no review asking for changes\n", $this->rework()->getDisplay());
    }

    public function testAFailedRunOfAnotherWorkflowStaysRedBesideAPassedOne(): void
    {
        $this->openedHere();
        $this->runs = [$this->ciRun('lint', CiRunState::Failed, 0), $this->ciRun('ci', CiRunState::Succeeded, 60)];

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testTheFailedRunOfAnotherPullRequestOnTheSameCommitIsNoRedCi(): void
    {
        $this->openedHere();
        $this->runs = [$this->ciRunOf('https://github.com/acme/widgets/pull/8', CiRunState::Failed), $this->ciRunOf(self::PULL, CiRunState::Succeeded)];

        self::assertSame("rework refused (nothing_to_rework): the current head of pull request 7 has no red CI run and no review asking for changes\n", $this->rework()->getDisplay());
    }

    public function testAFailedRunOfThisPullRequestUnderAnotherSpellingIsRedCi(): void
    {
        $this->openedHere();
        $this->runs = [$this->ciRunOf('https://github.com/Acme/Widgets/pull/7', CiRunState::Failed)];

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testAFailedRunUnderAnotherSpellingThatARerunPassedIsNoRedCi(): void
    {
        $this->openedHere();
        $this->runs = [$this->ciRunOf('https://github.com/Acme/Widgets/pull/7', CiRunState::Failed), $this->ciRunOf(self::PULL, CiRunState::Succeeded, 60)];

        self::assertSame("rework refused (nothing_to_rework): the current head of pull request 7 has no red CI run and no review asking for changes\n", $this->rework()->getDisplay());
    }

    // Shaped as a run of a fork's pull request on the same commit, because the forge names no pull request of such a run.
    #[TestWith(['pull_request'])]
    #[TestWith(['pull_request_target'])]
    public function testAFailedPullRequestRunThatNamesNoPullRequestIsNoRedCiBesideThisOnesPassedRun(string $event): void
    {
        $this->openedHere();
        $this->runs = [$this->unnamedRun($event, CiRunState::Failed), $this->ciRunOf(self::PULL, CiRunState::Succeeded, 60)];

        $tester = $this->rework();

        self::assertSame("rework refused (nothing_to_rework): the current head of pull request 7 has no red CI run and no review asking for changes\n", $tester->getDisplay());
        self::assertSame([[LedgerEventKind::ReworkRefused, 'nothing_to_rework']], $this->recorded());
    }

    public function testAFailedPushRunOnTheHeadStaysRedCiBesideThisOnesPassedRun(): void
    {
        $this->openedHere();
        $this->runs = [$this->ciRun('ci', CiRunState::Failed, 0), $this->ciRunOf(self::PULL, CiRunState::Succeeded, 60)];

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testAFailedSuiteOnTheHeadThatNamesNoPullRequestStaysRedCi(): void
    {
        $this->openedHere();
        $this->runs = [$this->unnamedRun('check_suite', CiRunState::Failed), $this->ciRunOf(self::PULL, CiRunState::Succeeded, 60)];

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testTheFourthRunIsRefusedAndTheTaskNeedsAPerson(): void
    {
        $this->openedHere();

        $displays = array_map(fn (int $attempt): string => $this->rework()->getDisplay(), range(1, 4));

        self::assertSame([
            "rework accepted: run 1 of 3\n",
            "rework accepted: run 2 of 3\n",
            "rework accepted: run 3 of 3\n",
            "rework refused (run_limit_reached): pull request 7 had its 3 rework runs, so the task needs a person\n",
        ], $displays);
        self::assertSame([
            [LedgerEventKind::ReworkAccepted, '1'],
            [LedgerEventKind::ReworkAccepted, '2'],
            [LedgerEventKind::ReworkAccepted, '3'],
            [LedgerEventKind::TaskNeedsPerson, 'run_limit_reached'],
        ], $this->recorded());
        self::assertSame(['3', self::PULL], $this->fieldsOfLastRow('runs', 'change'));
    }

    public function testTheTaskThatNeedsAPersonAfterItsReworkRunsRecordsTheReviewCyclesCause(): void
    {
        $this->openedHere();

        foreach (range(1, 4) as $attempt) {
            $this->rework();
        }

        self::assertSame(['review_cycles'], $this->fieldsOfLastRow('cause'));
    }

    public function testARefusalBesideTheLimitRecordsNoCause(): void
    {
        $this->openedHere();

        foreach (range(1, 5) as $attempt) {
            $this->rework();
        }

        self::assertSame([null], $this->fieldsOfLastRow('cause'));
    }

    public function testTheOwnerIsNoticedOnceWhenAFifthRunIsRefusedToo(): void
    {
        $this->openedHere();

        foreach (range(1, 5) as $attempt) {
            $this->rework();
        }

        self::assertCount(1, array_filter($this->recorded(), static fn (array $row): bool => LedgerEventKind::TaskNeedsPerson === $row[0]));
        self::assertSame([LedgerEventKind::ReworkRefused, 'run_limit_reached'], array_last($this->recorded()));
    }

    public function testALimitDecisionTheLedgerDidNotRecordLeavesNoPartOfIt(): void
    {
        $this->openedHere();
        $this->runsLedger = $runs = new InMemoryLedger(3);
        foreach (range(1, 3) as $attempt) {
            $this->rework();
        }

        $tester = $this->rework();

        self::assertSame("rework not decided: The ledger did not record the rework decision of pull request 7 of project \"acme\": the ledger is down\n", $tester->getDisplay());
        self::assertSame(3, $runs->count());
    }

    public function testRefusedDecisionsDoNotCountAsRuns(): void
    {
        $this->listRedPullRequest();
        $this->rework();
        $this->rework();
        $this->opened(self::PULL, Opening::Created);

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testRunsOfAnotherPullRequestOrProjectAreNotCounted(): void
    {
        $this->openedHere();
        $this->open[] = $this->change('https://github.com/acme/widgets/pull/8', self::HEAD);
        $this->opened('https://github.com/acme/widgets/pull/8', Opening::Created);
        $this->runs = [$this->ciRun('ci', CiRunState::Failed, 0)];
        foreach (range(1, 3) as $attempt) {
            $this->rework('acme', '8');
            $this->rework('beta', '7');
        }

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testAProjectPointedAtAnotherRepositoryCountsNoRunOfTheOldOnesPullRequest(): void
    {
        $this->openedHere();
        foreach (range(1, 3) as $attempt) {
            $this->rework();
        }
        $moved = 'https://github.com/acme/gadgets/pull/7';
        $this->open = [$this->change($moved, self::HEAD)];
        $this->runs = [$this->ciRunOf($moved, CiRunState::Failed)];
        $this->opened($moved, Opening::Created);

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testRunsRecordedUnderAnotherSpellingOfThePullRequestAreCounted(): void
    {
        $this->openedHere();
        foreach (range(1, 2) as $attempt) {
            $this->rework();
        }
        $this->open = [$this->change('https://github.com/Acme/Widgets/pull/7', self::HEAD)];

        self::assertSame("rework accepted: run 3 of 3\n", $this->rework()->getDisplay());
    }

    public function testAHeadThatMovedWhileItsCiWasReadIsNotDecidedAndCountsNoRun(): void
    {
        $this->openedHere();
        $this->openAfterCiRead = [$this->change(self::PULL, self::OTHER_HEAD)];

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework not decided: Pull request 7 of project \"acme\" closed or moved to another head while it was checked; run the command again.\n", $tester->getDisplay());
        self::assertSame([], $this->recorded());
    }

    public function testAPullRequestThatClosedWhileItsCiWasReadIsNotDecided(): void
    {
        $this->openedHere();
        $this->openAfterCiRead = [];

        self::assertSame("rework not decided: Pull request 7 of project \"acme\" closed or moved to another head while it was checked; run the command again.\n", $this->rework()->getDisplay());
        self::assertSame([], $this->recorded());
    }

    public function testAForgeThatCannotBeReadDecidesNothingAndRecordsNothing(): void
    {
        $this->openedHere();
        $this->forgeFails = true;

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework not decided: GitHub answered 502.\n", $tester->getDisplay());
        self::assertSame([], $this->recorded());
    }

    public function testTheCiStateOfAnotherHeadDecidesNothing(): void
    {
        $this->openedHere();
        $this->answeredHead = new CommitId(self::OTHER_HEAD);

        self::assertSame("rework not decided: The forge answered the CI state of another head.\n", $this->rework()->getDisplay());
        self::assertSame([], $this->recorded());
    }

    public function testADecisionTheLedgerDidNotRecordFailsTheCommand(): void
    {
        $this->runsLedger = new InMemoryLedger(0);
        $this->openedHere();

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework not decided: The ledger did not record the rework decision of pull request 7 of project \"acme\": the ledger is down\n", $tester->getDisplay());
    }

    public function testADecisionWhileAnotherDecisionOfThePullRequestRunsIsNotTakenAndRecordsNothing(): void
    {
        $this->openedHere();
        $other = $this->locks->createLock(ReworkRuns::subjectOf($this->change(self::PULL, self::HEAD)));
        self::assertTrue($other->acquire());

        $tester = $this->rework();
        $other->release();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework not decided: Another rework decision of pull request 7 of project \"acme\" is running; run the command again once it ended.\n", $tester->getDisplay());
        self::assertSame([], $this->recorded());
    }

    public function testTheKeyOfAProjectAndANumberDoesNotCollideWithAShiftedSplit(): void
    {
        self::assertNotSame(new ReworkRequest('acme1', 7)->key(), new ReworkRequest('acme', 17)->key());
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->ledger = $this->runsLedger = self::getContainer()->get(Ledger::class);
        $this->locks = new LockFactory(new InMemoryStore());
    }

    private function listRedPullRequest(): void
    {
        $this->open = [$this->change(self::PULL, self::HEAD)];
        $this->runs = [$this->ciRunOf(self::PULL, CiRunState::Failed)];
    }

    private function openedHere(): void
    {
        $this->listRedPullRequest();
        $this->opened(self::PULL, Opening::Created);
    }

    // Shaped as PushRecords records an opening, because the opening check reads only those rows.
    private function opened(string $change, Opening $opening, string $project = 'acme'): void
    {
        $payload = ['project' => $project, 'branch' => 'feat/7', 'head' => self::HEAD, 'change' => $change, 'opening' => $opening->value];
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function change(string $address, string $head): OpenChange
    {
        return new OpenChange(new ChangeId($address), new CommitId($head), new DateTimeImmutable('2026-12-01T10:00:00Z'));
    }

    // A push run, because a run that names no pull request counts only when it ran on the head itself.
    private function ciRun(string $workflow, CiRunState $state, int $second): CiRun
    {
        return new CiRun(new CiRunOrigin($workflow, 'push', null), $state, new DateTimeImmutable('2026-12-01T10:00:00Z')->modify(sprintf('+%d seconds', $second)));
    }

    private function unnamedRun(string $event, CiRunState $state): CiRun
    {
        return new CiRun(new CiRunOrigin('ci', $event, null), $state, new DateTimeImmutable('2026-12-01T10:00:00Z'));
    }

    private function ciRunOf(string $change, CiRunState $state, int $second = 0): CiRun
    {
        return new CiRun(new CiRunOrigin('ci', 'pull_request', new ChangeId($change)), $state, new DateTimeImmutable('2026-12-01T10:00:00Z')->modify(sprintf('+%d seconds', $second)));
    }

    private function rework(string $project = 'acme', string $number = '7'): CommandTester
    {
        $decide = new DecideRework($this->openChanges(), new OpenedByThisInstall($this->ledger), new SentBackHead($this->headChecks(), $this->changeRequests()), new ReworkRuns($this->runsLedger), $this->locks);
        $application = new Application();
        $application->addCommand(new ReworkPullRequestCommand($decide));
        $tester = new CommandTester($application->find('intakt:build:rework'));
        $tester->execute(['project' => $project, 'number' => $number]);

        return $tester;
    }

    private function openChanges(): OpenChanges
    {
        $changes = self::createStub(OpenChanges::class);
        $changes->method('listOpen')->willReturnCallback(fn (): OpenChangeListing => $this->forgeFails ? throw new ForgeReadFailed('GitHub answered 502.') : OpenChangeListing::listed($this->open, null));

        return $changes;
    }

    // The listing may change once the CI is read, because a push or a close can come between the checks and the count.
    private function headChecks(): HeadChecks
    {
        $checks = self::createStub(HeadChecks::class);
        $checks->method('ciStateOf')->willReturnCallback(function (string $project, CommitId $head): CiState {
            $this->open = $this->openAfterCiRead ?? $this->open;

            return new CiState($this->answeredHead ?? $head, $this->runs);
        });

        return $checks;
    }

    private function changeRequests(): ChangeRequests
    {
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('areAskedOn')->willReturn($this->changesAsked);

        return $requests;
    }

    /**
     * @return list<array{LedgerEventKind, ?string}>
     */
    private function recorded(): array
    {
        $rows = [];

        foreach ($this->ledger->readInOrder() as $recorded) {
            if (LedgerEventKind::ChangeOpened === $recorded->event->kind) {
                continue;
            }

            $fields = PayloadFields::of($recorded);
            $rows[] = [$recorded->event->kind, $fields->text('reason') ?? $fields->text('run')];
        }

        return $rows;
    }

    /**
     * @return list<?string>
     */
    private function fieldsOfLastRow(string ...$names): array
    {
        $last = array_last([...$this->ledger->readInOrder()]);
        self::assertInstanceOf(RecordedEvent::class, $last);
        $fields = PayloadFields::of($last);

        return array_map($fields->text(...), array_values($names));
    }
}
