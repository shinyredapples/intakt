<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use DateTimeImmutable;
use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Core\Build\UseCase\ReworkPullRequest\DecideRework;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkDecision;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkNotDecided;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkPullRequestCommand;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRequest;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRuns;
use Intakt\Core\Build\UseCase\ReworkPullRequest\SentBackHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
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
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(ReworkPullRequestCommand::class)]
#[CoversClass(DecideRework::class)]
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
#[UsesClass(OpenChange::class)]
#[UsesClass(OpenChangeListing::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
// On the install's SQLite ledger, so each decision is read back as the next run of the command reads it.
final class ReworkPullRequestCommandTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OTHER_HEAD = 'cccccccccccccccccccccccccccccccccccccccc';

    private Ledger $ledger;
    private LockFactory $locks;

    /** @var list<OpenChange> */
    private array $open = [];

    private bool $createdByIntakt = true;

    /** @var list<CiRun> */
    private array $runs = [];

    private ?CommitId $answeredHead = null;

    private bool $changesAsked = false;

    private bool $forgeFails = false;

    public function testAPullRequestOfAnotherAuthorIsRefusedWithItsReason(): void
    {
        $this->openRedPullRequest();
        $this->createdByIntakt = false;

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework refused (not_opened_by_intakt): this install did not open pull request 7\n", $tester->getDisplay());
        self::assertSame([[LedgerEventKind::ReworkRefused, 'not_opened_by_intakt']], $this->recorded());
    }

    public function testAHeadWithGreenCiAndNoReviewAskingForChangesIsRefusedWithItsReason(): void
    {
        $this->open = [$this->change(self::PULL, self::HEAD)];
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
        $this->openRedPullRequest();

        $tester = $this->rework();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame("rework accepted: run 1 of 3\n", $tester->getDisplay());
        self::assertSame([[LedgerEventKind::ReworkAccepted, '1']], $this->recorded());
        self::assertSame(['acme', '7', self::PULL, self::HEAD], $this->fieldsOfLastRow('project', 'number', 'change', 'head'));
    }

    public function testAHeadWhoseReviewAsksForChangesIsAccepted(): void
    {
        $this->open = [$this->change(self::PULL, self::HEAD)];
        $this->runs = [$this->ciRun('ci', CiRunState::Succeeded, 0)];
        $this->changesAsked = true;

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testAFailedRunThatARerunOfTheSameWorkflowPassedIsNoRedCi(): void
    {
        $this->open = [$this->change(self::PULL, self::HEAD)];
        $this->runs = [$this->ciRun('ci', CiRunState::Failed, 0), $this->ciRun('ci', CiRunState::Succeeded, 60)];

        self::assertSame("rework refused (nothing_to_rework): the current head of pull request 7 has no red CI run and no review asking for changes\n", $this->rework()->getDisplay());
    }

    public function testAFailedRunOfAnotherWorkflowStaysRedBesideAPassedOne(): void
    {
        $this->open = [$this->change(self::PULL, self::HEAD)];
        $this->runs = [$this->ciRun('lint', CiRunState::Failed, 0), $this->ciRun('ci', CiRunState::Succeeded, 60)];

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testTheFourthRunIsRefusedAndTheTaskNeedsAPerson(): void
    {
        $this->openRedPullRequest();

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
            [LedgerEventKind::ReworkRefused, 'run_limit_reached'],
            [LedgerEventKind::TaskNeedsPerson, '3'],
        ], $this->recorded());
    }

    public function testTheOwnerIsNoticedOnceWhenAFifthRunIsRefusedToo(): void
    {
        $this->openRedPullRequest();

        foreach (range(1, 5) as $attempt) {
            $this->rework();
        }

        self::assertCount(1, array_filter($this->recorded(), static fn (array $row): bool => LedgerEventKind::TaskNeedsPerson === $row[0]));
        self::assertSame([LedgerEventKind::ReworkRefused, 'run_limit_reached'], array_last($this->recorded()));
    }

    public function testRefusedDecisionsDoNotCountAsRuns(): void
    {
        $this->openRedPullRequest();
        $this->createdByIntakt = false;
        $this->rework();
        $this->rework();
        $this->createdByIntakt = true;

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testRunsOfAnotherPullRequestOrProjectAreNotCounted(): void
    {
        $this->openRedPullRequest();
        $this->open[] = $this->change('https://github.com/acme/widgets/pull/8', self::HEAD);
        foreach (range(1, 3) as $attempt) {
            $this->rework('acme', '8');
            $this->rework('beta', '7');
        }

        self::assertSame("rework accepted: run 1 of 3\n", $this->rework()->getDisplay());
    }

    public function testAForgeThatCannotBeReadDecidesNothingAndRecordsNothing(): void
    {
        $this->openRedPullRequest();
        $this->forgeFails = true;

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework not decided: GitHub answered 502.\n", $tester->getDisplay());
        self::assertSame([], $this->recorded());
    }

    public function testTheCiStateOfAnotherHeadDecidesNothing(): void
    {
        $this->openRedPullRequest();
        $this->answeredHead = new CommitId(self::OTHER_HEAD);

        self::assertSame("rework not decided: The forge answered the CI state of another head.\n", $this->rework()->getDisplay());
        self::assertSame([], $this->recorded());
    }

    public function testADecisionTheLedgerDidNotRecordFailsTheCommand(): void
    {
        $this->ledger = new InMemoryLedger(0);
        $this->openRedPullRequest();

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework not decided: The ledger did not record the rework decision of pull request 7 of project \"acme\": the ledger is down\n", $tester->getDisplay());
    }

    public function testADecisionWhileAnotherDecisionOfThePullRequestRunsIsNotTakenAndRecordsNothing(): void
    {
        $this->openRedPullRequest();
        $other = $this->locks->createLock(new ReworkRequest('acme', 7)->key());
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
        $this->ledger = self::getContainer()->get(Ledger::class);
        $this->locks = new LockFactory(new InMemoryStore());
    }

    private function openRedPullRequest(): void
    {
        $this->open = [$this->change(self::PULL, self::HEAD)];
        $this->runs = [$this->ciRun('ci', CiRunState::Failed, 0)];
    }

    private function change(string $address, string $head): OpenChange
    {
        return new OpenChange(new ChangeId($address), new CommitId($head), new DateTimeImmutable('2026-12-01T10:00:00Z'));
    }

    private function ciRun(string $workflow, CiRunState $state, int $second): CiRun
    {
        return new CiRun(new CiRunOrigin($workflow, 'pull_request', null), $state, new DateTimeImmutable('2026-12-01T10:00:00Z')->modify(sprintf('+%d seconds', $second)));
    }

    private function rework(string $project = 'acme', string $number = '7'): CommandTester
    {
        $application = new Application();
        $application->addCommand(new ReworkPullRequestCommand(new DecideRework($this->openChanges(), $this->authorship(), new SentBackHead($this->headChecks(), $this->changeRequests()), new ReworkRuns($this->ledger), $this->locks)));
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

    private function authorship(): ChangeAuthorship
    {
        $authorship = self::createStub(ChangeAuthorship::class);
        $authorship->method('isCreatedByIntakt')->willReturn($this->createdByIntakt);

        return $authorship;
    }

    private function headChecks(): HeadChecks
    {
        $checks = self::createStub(HeadChecks::class);
        $checks->method('ciStateOf')->willReturnCallback(fn (string $project, CommitId $head): CiState => new CiState($this->answeredHead ?? $head, $this->runs));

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
            $fields = PayloadFields::of($recorded);
            $rows[] = [$recorded->event->kind, $fields->text('reason') ?? $fields->text('run') ?? $fields->text('runs')];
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
