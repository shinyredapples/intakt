<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\ParkedTask;
use Intakt\Core\Build\Domain\BugPart;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Build\Infrastructure\RecordedSplitUmbrellas;
use Intakt\Core\Build\Infrastructure\StoredParkedQuestions;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Maintainer\Contract\HandOver;
use Intakt\Core\Maintainer\Contract\Holder;
use Intakt\Core\Maintainer\Contract\PriorityShare;
use Intakt\Core\Maintainer\Domain\FlowReport;
use Intakt\Core\Maintainer\UseCase\ShowFlowReport\ShowFlowReportCommand;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Core\Watcher\Contract\EligibilityLabels;
use Intakt\Core\Watcher\Contract\ProjectEligibilityLabel;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\IssueCommentReads;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Intakt\Plugin\GitHubForge\Contract\LabelApplication;
use Intakt\Plugin\GitHubForge\Contract\MilestoneItem;
use Intakt\Plugin\GitHubForge\Contract\MilestoneReads;
use Intakt\Plugin\GitHubForge\Contract\OpenMilestone;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubForge\Contract\OutgoingTextScan;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;
use Intakt\Plugin\GitHubForge\Contract\WrittenComment;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakeRules;
use Intakt\Plugin\GitHubWorkSource\Domain\IssueReferences;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\CompleteListing;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\FollowUpFiling;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\GitHubWorkSource;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\IntakeStore;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\OpenWorkOfPlan;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\PullRequestsOfTasks;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\SteeringCheck;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\UmbrellaClosing;
use Intakt\Plugin\WorkSource\Contract\HeldTask;
use Intakt\Plugin\WorkSource\Contract\Milestone;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskChange;
use Intakt\Plugin\WorkSource\Contract\TaskNumber;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\GitHubForge\ScriptedIssue;
use Intakt\Tests\Plugin\GitHubWorkSource\ChangesOfRecordedBranches;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use Intakt\Tests\Plugin\GitHubWorkSource\RecordedIssueReads;
use Intakt\Tests\Plugin\GitHubWorkSource\RecordedPullRequestBranches;
use Intakt\Tests\Plugin\GitHubWorkSource\RecordedTaskCloses;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\ErrorHandler\BufferingLogger;

// Over the real work source on recorded forge answers and a SQLite database holding the parked questions, so the figures printed are the ones a running install gives.
#[CoversClass(ShowFlowReportCommand::class)]
#[CoversClass(GitHubWorkSource::class)]
#[UsesClass(SteeringCheck::class)]
#[CoversClass(OpenWorkOfPlan::class)]
#[CoversClass(IntakePlan::class)]
#[UsesClass(FlowReport::class)]
#[UsesClass(HandOver::class)]
#[UsesClass(Holder::class)]
#[UsesClass(PriorityShare::class)]
#[UsesClass(OpenWork::class)]
#[UsesClass(OpenTask::class)]
#[UsesClass(Milestone::class)]
#[UsesClass(MilestoneItem::class)]
#[UsesClass(ParkedTask::class)]
#[UsesClass(TaskChange::class)]
#[UsesClass(TaskNumber::class)]
#[UsesClass(StoredParkedQuestions::class)]
#[UsesClass(RecordedSplitUmbrellas::class)]
#[UsesClass(CompleteListing::class)]
#[UsesClass(PullRequestsOfTasks::class)]
#[UsesClass(UmbrellaClosing::class)]
#[UsesClass(IntakeStore::class)]
#[UsesClass(EligibilityLabels::class)]
#[UsesClass(ProjectEligibilityLabel::class)]
#[UsesClass(IntakeRules::class)]
final class ShowFlowReportCommandTest extends KernelTestCase
{
    private const float THIRD = 1 / 3;

    private IntakeStore $store;
    private Connection $connection;
    private RecordedIssueReads $reads;
    private RecordedPullRequestBranches $branches;
    private BufferingLogger $logger;
    private InMemoryLedger $ledger;

    /** @var array<int, list<WrittenComment>> */
    private array $comments = [];

    /** @var list<OpenMilestone> */
    private array $milestones = [];

    /** @var array<string, bool> */
    private array $writers = ['ana' => true, 'lee' => true, 'mallory' => false];

    /** @var array<string, ReviewStatus> */
    private array $rounds = [];

    public function testAHandOverHoldsAThreeLevelUmbrellaChainAndNotAPartLineAnUntrustedAccountCommented(): void
    {
        $this->reads->lists([
            Issues::task(1, ['intakt', 'priority:urgent']),
            Issues::task(2, ['intakt', 'priority:urgent']),
            Issues::task(3),
            Issues::task(4, ['intakt'], ['body' => 'Waits for #3']),
            Issues::task(5),
            Issues::task(6),
        ]);
        $this->umbrellas(2, 3, 5);
        $this->comments = [
            2 => [new WrittenComment('ana', true, false, "Part 1 of 2:\nWaits for #1")],
            3 => [new WrittenComment('intakt[bot]', false, true, 'Waits for #2')],
            5 => [new WrittenComment('mallory', true, false, 'Waits for #1')],
        ];
        $this->milestones = [
            new OpenMilestone(10, 'v1', $this->moment('2026-11-01'), [new MilestoneItem(1), new MilestoneItem(2), new MilestoneItem(99)]),
            new OpenMilestone(11, 'v2', $this->moment('2026-11-01'), [new MilestoneItem(3)]),
            new OpenMilestone(12, 'Later', $this->moment('2027-01-01'), [new MilestoneItem(4)]),
            new OpenMilestone(9, 'v0', $this->moment('2026-10-01'), []),
        ];
        $this->park(1);
        $this->park(6);

        $tester = $this->show($this->source());

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(<<<'TEXT'
            Flow report of project alpha:
            Hand-overs by what they hold:
              #1 Task 1: parked on a question for a session, holds 3 open tasks
              #6 Task 6: parked on a question for a session, holds 0 open tasks
            Overdue milestones with open work:
              v1 (#10, due 2026-11-01): 2 open tasks
              v2 (#11, due 2026-11-01): 1 open tasks
              v0 (#9, due 2026-10-01): no open item, one to close (the owner decides)
            Priority mix of the open tasks:
              urgent: 2 (33.3%)
              high: 0 (0%)
              normal: 4 (66.7%)
              low: 0 (0%)

            TEXT, $tester->getDisplay());
    }

    public function testAWaitLineInACommentOfATaskThatIsNoUmbrellaAddsNothingAndCostsNoRead(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2)]);
        $this->comments = [2 => [new WrittenComment('ana', true, false, 'Waits for #1')]];
        $this->park(1);

        $display = $this->show($this->source(static fn (): never => throw new ForgeReadFailed('read')))->getDisplay();

        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 0 open tasks', $display);
    }

    public function testAPartLineAnotherAppPostedWithAWritersTokenAddsNothingToAnUmbrellasWaits(): void
    {
        $issue = new ScriptedIssue();
        $issue->byOwnerThroughAnApp('Waits for #1', 999);
        $this->comments = [2 => $issue->comments()->writtenOn(ScriptedIssue::PROJECT, ScriptedIssue::NUMBER)];
        $this->writers['owner'] = true;
        $this->reads->lists([Issues::task(1), Issues::task(2)]);
        $this->umbrellas(2);
        $this->park(1);

        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 0 open tasks', $this->show($this->source())->getDisplay());
    }

    public function testAWaitByAWriterWhoHasSinceLostWriteAccessNoLongerCountsOnAnUnchangedListing(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2, ['intakt'], ['body' => 'Waits for #1', 'author' => 'lee'])]);
        $this->park(1);
        $source = $this->source();
        self::assertStringContainsString('holds 1 open tasks', $this->show($source)->getDisplay());

        $this->writers['lee'] = false;
        $this->reads->listsUnchanged();

        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 0 open tasks', $this->show($source)->getDisplay());
    }

    public function testAWaitOnATrustedOpenPullRequestCountsAgainstTheTaskItCloses(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2, ['intakt'], ['body' => 'Waits for #3']), Issues::pullRequest(3, 'Fixes #1')]);
        $this->park(1);

        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 1 open tasks', $this->show($this->source())->getDisplay());
    }

    public function testAWaitOnTheSecondTrustedPullRequestClosingATaskCountsAgainstThatTaskAsTheQueueHoldsIt(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2, ['intakt'], ['body' => 'Waits for #4']), Issues::pullRequest(3, 'Fixes #1'), Issues::pullRequest(4, 'Fixes #1')]);
        $this->park(1);
        $source = $this->source();

        self::assertSame([2], array_map(static fn (HeldTask $held): int => $held->task->number, $source->queue('alpha')->held()));
        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 1 open tasks', $this->show($source)->getDisplay());
    }

    public function testAWaitOnTheTasksOwnPullRequestHoldsNoOtherTaskThatPullRequestCloses(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2, ['intakt'], ['body' => 'Waits for #4']), Issues::pullRequest(3, 'Fixes #1'), Issues::pullRequest(4, "Fixes #1\nFixes #2")]);
        $this->park(1);
        $source = $this->source();

        self::assertSame([], $source->queue('alpha')->held());
        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 0 open tasks', $this->show($source)->getDisplay());
    }

    public function testAWaitOnAPullRequestOnTheWaitingTasksBranchThatClosesAnotherTaskCountsAsTheQueueHoldsIt(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2, ['intakt'], ['body' => 'Waits for #4']), Issues::pullRequest(4, 'Fixes #1')]);
        $this->branches->branchOf[4] = 'feat/2-task';
        $this->park(1);
        $source = $this->source();

        self::assertSame([2], array_map(static fn (HeldTask $held): int => $held->task->number, $source->queue('alpha')->held()));
        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 1 open tasks', $this->show($source)->getDisplay());
    }

    public function testAWaitOnAPullRequestWhoseAuthorHasSinceLostWriteAccessNoLongerCountsOnAnUnchangedListing(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2, ['intakt'], ['body' => 'Waits for #3']), Issues::pullRequest(3, 'Fixes #1', 'lee')]);
        $this->park(1);
        $source = $this->source();
        self::assertStringContainsString('holds 1 open tasks', $this->show($source)->getDisplay());

        $this->writers['lee'] = false;
        $this->reads->listsUnchanged();

        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 0 open tasks', $this->show($source)->getDisplay());
    }

    public function testAWaitOnATrustedPullRequestOnTheTaskBranchCountsAgainstTheTask(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2, ['intakt'], ['body' => 'Waits for #3']), Issues::pullRequest(3, '')]);
        $this->branches->branchOf[3] = 'feat/1-task';
        $this->park(1);

        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 1 open tasks', $this->show($this->source())->getDisplay());
    }

    public function testAWaitOnAPullRequestByAnUntrustedAccountCountsForNoTask(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2, ['intakt'], ['body' => 'Waits for #3']), Issues::pullRequest(3, 'Fixes #1', 'mallory')]);
        $this->park(1);

        self::assertStringContainsString('#1 Task 1: parked on a question for a session, holds 0 open tasks', $this->show($this->source())->getDisplay());
    }

    public function testATaskWhosePullRequestsStoredRoundWaitsOnYouIsAHandOverToAPerson(): void
    {
        $this->reads->lists([Issues::task(1), Issues::task(2, ['intakt'], ['body' => 'Waits for #1']), Issues::pullRequest(3, 'Fixes #1')]);
        $this->rounds = ['https://github.com/acme/alpha/pull/3' => ReviewStatus::WaitingOnYou];

        self::assertStringContainsString("Hand-overs by what they hold:\n  #1 Task 1: its review waits on you, holds 1 open tasks\n", $this->show($this->source())->getDisplay());
    }

    public function testAStatusLabelWithoutTheStoredStateMakesNoHandOver(): void
    {
        $this->reads->lists([Issues::task(1, ['intakt', 'status:waiting-on-you']), Issues::task(2, ['intakt', 'status:parked']), Issues::pullRequest(3, 'Fixes #1')]);
        $this->rounds = ['https://github.com/acme/alpha/pull/3' => ReviewStatus::InReview];

        self::assertStringContainsString("Hand-overs by what they hold:\n  no task waits on a session or a person\n", $this->show($this->source())->getDisplay());
    }

    public function testMoreUrgentTasksThanTheOwnersThresholdIsPrintedAsAFindingAndNoLabelChanges(): void
    {
        $this->reads->lists([Issues::task(1, ['intakt', 'priority:urgent']), Issues::task(2), Issues::task(3), Issues::task(4)]);

        $display = $this->show($this->source(), 0.2)->getDisplay();

        self::assertStringContainsString("  urgent: 1 (25%)\n  high: 0 (0%)\n  normal: 3 (75%)\n  low: 0 (0%)\n  finding for the session: more than 20% of the open tasks are urgent (maintainer.urgent_share)\n", $display);
    }

    #[DataProvider('configuredShares')]
    public function testTheFindingNamesTheConfiguredShareCutToFourDecimalsWithoutRoundingItUp(float $share, string $printed): void
    {
        $this->reads->lists([Issues::task(1, ['intakt', 'priority:urgent'])]);

        $display = $this->show($this->source(), $share)->getDisplay();

        self::assertStringContainsString(sprintf('finding for the session: more than %s of the open tasks are urgent', $printed), $display);
    }

    /**
     * @return iterable<string, array{float, string}>
     */
    public static function configuredShares(): iterable
    {
        yield 'just below a four-decimal step' => [0.99999899999999, '99.9998%'];
        yield 'just below one' => [0.99999999999999, '99.9999%'];
        yield 'two decimals' => [0.9999, '99.99%'];
        yield 'one third' => [1 / 3, '33.3333%'];
        yield 'a whole percent' => [0.2, '20%'];
        yield 'negative zero' => [-0.0, '0%'];
        yield 'just below the smallest step' => [9.999999999999997e-7, '0%'];
        yield 'the smallest step' => [0.000001, '0.0001%'];
        yield 'just below a step in scientific notation' => [0.0000999999, '0.0099%'];
        yield 'a share whose exact expansion is lower' => [0.29, '29%'];
    }

    public function testAnEmptyListingSaysThereIsNothingInEachFigure(): void
    {
        $this->reads->lists([]);

        $display = $this->show($this->source())->getDisplay();

        self::assertStringContainsString("Hand-overs by what they hold:\n  no task waits on a session or a person\n", $display);
        self::assertStringContainsString("Overdue milestones with open work:\n  none\n", $display);
        self::assertStringContainsString("Priority mix of the open tasks:\n  no open task\n", $display);
    }

    public function testACommentThatCannotBeReadPrintsNoReportAndFails(): void
    {
        $this->reads->lists([Issues::task(1)]);
        $this->umbrellas(1);
        $source = $this->source(static fn (): never => throw new ForgeReadFailed('GitHub answered 502 to a read of the comments.'));

        $tester = $this->show($source);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('could not be read in full, so no report is shown', preg_replace('/\s+/', ' ', $tester->getErrorOutput()) ?? '');
        self::assertStringContainsString('GitHub answered 502 to a read of the comments.', $this->loggedWarnings());
    }

    public function testAListingThatCameBackShortPrintsNoReportAndWritesTheErrorToStandardError(): void
    {
        $tester = $this->show($this->source());

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('could not be read in full, so no report is shown', preg_replace('/\s+/', ' ', $tester->getErrorOutput()) ?? '');
    }

    public function testATitleHoldingControlCharactersIsPrintedWithoutThem(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('openWork')->willReturn(new OpenWork([new OpenTask(7, "Fix \e[2J\u{9B}x\u{202E}y", TaskPriority::Normal, [])], []));
        $parked = self::createStub(ParkedQuestions::class);
        $parked->method('tasksOf')->willReturn([new ParkedTask(7)]);

        $display = $this->show($source, self::THIRD, $parked)->getDisplay();

        self::assertStringContainsString("  #7 Fix  [2J x y: parked on a question for a session, holds 0 open tasks\n", $display);
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->store = new IntakeStore($entities);
        $this->connection = $entities->getConnection();
        $this->reads = new RecordedIssueReads();
        $this->branches = new RecordedPullRequestBranches($this->reads);
        $this->logger = new BufferingLogger();
        $this->ledger = new InMemoryLedger();
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
        parent::tearDown();
    }

    private function umbrellas(int ...$tasks): void
    {
        foreach ($tasks as $task) {
            $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskSplitPlanned, sprintf('{"project":"alpha","task":"%d","run":"r1","parts":[],"labels":[]}', $task), 'split-'.$task));
        }
    }

    private function moment(string $day): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $day.' 08:00', new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);

        return $moment;
    }

    private function park(int $task): void
    {
        $record = new ParkedTaskRecord('alpha', $task, BuildQuestion::forMissingBugParts([BugPart::When]), $this->moment('2026-11-19'), null);
        $this->connection->insert(ParkedTaskRecord::TABLE, $record->row(), ParkedTaskRecord::rowTypes());
    }

    private function source(?callable $commentRead = null): GitHubWorkSource
    {
        $histories = self::createStub(IssueHistories::class);
        $histories->method('of')->willReturnCallback(function (string $project, int $number): IssueHistory {
            $listed = $this->reads->lastListed[$number];

            return new IssueHistory($listed->author, array_map(static fn (string $label): LabelApplication => new LabelApplication($label, 'ana'), [...$listed->labels]), $listed->body, $listed->labels);
        });
        $accounts = self::createStub(SteeringAccounts::class);
        $accounts->method('steers')->willReturnCallback(fn (string $project, string $account): bool => $this->writers[$account] ?? false);
        $comments = self::createStub(IssueCommentReads::class);
        $comments->method('writtenOn')->willReturnCallback($commentRead ?? fn (string $project, int $number): array => $this->comments[$number] ?? []);
        $milestones = self::createStub(MilestoneReads::class);
        $milestones->method('openOf')->willReturnCallback(fn (): array => $this->milestones);
        $repositories = self::createStub(ConfiguredRepositories::class);
        $repositories->method('nameOf')->willReturn('acme/alpha');
        $references = new IssueReferences();
        $umbrellas = new RecordedSplitUmbrellas($this->ledger);
        $listing = new CompleteListing($this->reads, $histories, $accounts, $this->store, new EligibilityLabels(new ProjectEligibilityLabel('alpha', 'intakt')), $references, $this->logger, $umbrellas);
        $pullRequests = new PullRequestsOfTasks($this->branches, $histories, $accounts, $references);
        $openWork = new OpenWorkOfPlan($histories, $accounts, $references, $comments, $milestones, $umbrellas, $repositories, $pullRequests);
        $closing = new UmbrellaClosing($umbrellas, self::createStub(TaskParts::class), new RecordedTaskCloses(), $this->logger);

        return new GitHubWorkSource($listing, new SteeringCheck($histories, $accounts, $references), $this->store, $pullRequests, $openWork, $this->logger, $closing, ChangesOfRecordedBranches::kindsOf(), new FollowUpFiling(self::createStub(TaskParts::class), self::createStub(OutgoingTextScan::class)));
    }

    private function show(WorkSource $source, float $urgentShare = self::THIRD, ?ParkedQuestions $parked = null): CommandTester
    {
        $rounds = self::createStub(LatestRoundStatus::class);
        $rounds->method('of')->willReturnCallback(fn (string $project, string $change): ?ReviewStatus => $this->rounds[$change] ?? null);
        $application = new Application();
        $application->addCommand(new ShowFlowReportCommand($source, $parked ?? new StoredParkedQuestions($this->connection), $rounds, new MockClock('2026-11-20 10:00:00'), $urgentShare));
        $tester = new CommandTester($application->find('intakt:maintainer:flow-report'));
        $tester->execute(['project' => 'alpha'], ['capture_stderr_separately' => true]);

        return $tester;
    }

    private function loggedWarnings(): string
    {
        $warnings = array_filter($this->logger->cleanLogs(), static fn (mixed $record): bool => is_array($record) && 'warning' === $record[0]);

        return implode("\n", array_filter(array_column(array_column($warnings, 2), 'reason'), is_string(...)));
    }
}
