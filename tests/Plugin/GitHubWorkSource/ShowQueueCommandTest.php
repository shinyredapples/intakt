<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\UmbrellaTasks;
use Intakt\Core\Build\Infrastructure\RecordedSplitUmbrellas;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Watcher\Contract\EligibilityLabels;
use Intakt\Core\Watcher\Contract\ProjectEligibilityLabel;
use Intakt\Core\Watcher\Contract\ProjectNamesNoEligibilityLabel;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\IssueCommentReads;
use Intakt\Plugin\GitHubForge\Contract\IssueHistories;
use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Intakt\Plugin\GitHubForge\Contract\LabelApplication;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\GitHubForge\Contract\MilestoneReads;
use Intakt\Plugin\GitHubForge\Contract\OutgoingTextScan;
use Intakt\Plugin\GitHubForge\Contract\SteeringAccounts;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;
use Intakt\Plugin\GitHubWorkSource\Domain\HeldIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakePlan;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakeRules;
use Intakt\Plugin\GitHubWorkSource\Domain\IntakeValidator;
use Intakt\Plugin\GitHubWorkSource\Domain\IssueReferences;
use Intakt\Plugin\GitHubWorkSource\Domain\ItemReading;
use Intakt\Plugin\GitHubWorkSource\Domain\ListingRows;
use Intakt\Plugin\GitHubWorkSource\Domain\Priority;
use Intakt\Plugin\GitHubWorkSource\Domain\QueuedIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\QueueOrder;
use Intakt\Plugin\GitHubWorkSource\Domain\StoredIssue;
use Intakt\Plugin\GitHubWorkSource\Domain\SyncState;
use Intakt\Plugin\GitHubWorkSource\Domain\TaskBranchName;
use Intakt\Plugin\GitHubWorkSource\Domain\Vouching;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\CompleteListing;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\FollowUpFiling;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\GitHubWorkSource;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\IntakeStore;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\OpenWorkOfPlan;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\PullRequestsOfTasks;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\SteeringCheck;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\UmbrellaClosing;
use Intakt\Plugin\GitHubWorkSource\UseCase\ShowQueue\ShowQueueCommand;
use Intakt\Plugin\WorkSource\Contract\HeldTask;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\ErrorHandler\BufferingLogger;

// The command over the real work source on recorded forge answers, so the order it prints is the one the rules compute.
#[CoversClass(ShowQueueCommand::class)]
#[UsesClass(GitHubWorkSource::class)]
#[UsesClass(SteeringCheck::class)]
#[UsesClass(CompleteListing::class)]
#[UsesClass(PullRequestsOfTasks::class)]
#[UsesClass(IntakeStore::class)]
#[UsesClass(EligibilityLabels::class)]
#[UsesClass(ProjectEligibilityLabel::class)]
#[UsesClass(ProjectNamesNoEligibilityLabel::class)]
#[UsesClass(IntakeRules::class)]
#[UsesClass(IntakePlan::class)]
#[UsesClass(IntakeValidator::class)]
#[UsesClass(HeldIssue::class)]
#[UsesClass(IssueReferences::class)]
#[UsesClass(ItemReading::class)]
#[UsesClass(ListingRows::class)]
#[UsesClass(Priority::class)]
#[UsesClass(QueuedIssue::class)]
#[UsesClass(QueueOrder::class)]
#[UsesClass(StoredIssue::class)]
#[UsesClass(SyncState::class)]
#[UsesClass(TaskBranchName::class)]
#[UsesClass(Vouching::class)]
#[UsesClass(WorkQueue::class)]
#[UsesClass(Task::class)]
#[UsesClass(HeldTask::class)]
#[UsesClass(RecordedSplitUmbrellas::class)]
#[UsesClass(UmbrellaTasks::class)]
#[UsesClass(UmbrellaClosing::class)]
final class ShowQueueCommandTest extends KernelTestCase
{
    private IntakeStore $store;
    private RecordedIssueReads $reads;
    private BufferingLogger $logger;
    private string $eligibilityLabel = 'intakt';
    private InMemoryLedger $ledger;
    private RecordedTaskCloses $closes;

    public function testShowingTheQueueNeverClosesAnUmbrellaWhosePartsAreAllClosed(): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskSplitPlanned, '{"project":"alpha","task":"7","run":"r1","parts":[],"labels":[]}', 'split-7'));
        $this->ledger->append(new LedgerEvent(LedgerEventKind::TaskSplit, '{"project":"alpha","task":"7","run":"r1","parts":[201,202]}', 'split-7'));
        $this->reads->lists([Issues::task(7)]);

        $tester = $this->show('alpha');

        self::assertSame("Pick order of project alpha:\n  no task is ready\nHeld tasks of project alpha:\n  #7 Task 7: split into parts, which are built in its place\n", $tester->getDisplay());
        self::assertSame([], $this->closes->closed);
    }

    public function testThePickOrderPutsTheReworkFirstThenTheUrgentTaskThenPriorityThenDueDate(): void
    {
        $this->reads->lists([
            Issues::task(1, ['intakt', 'priority:low']),
            Issues::task(2, ['intakt', 'priority:high'], ['due' => '2026-12-01T08:00:00Z']),
            Issues::task(3, ['intakt'], ['due' => '2026-12-05T08:00:00Z']),
            Issues::task(4),
            Issues::task(5, ['intakt', 'priority:urgent']),
            Issues::task(6),
            Issues::pullRequest(20, 'Closes #6'),
        ]);

        $tester = $this->show('alpha');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(<<<'TEXT'
            Pick order of project alpha:
              1. #6 Task 6 (rework of #20)
              2. #5 Task 5
              3. #2 Task 2
              4. #3 Task 3
              5. #4 Task 4
              6. #1 Task 1
            Held tasks of project alpha:
              no task is held

            TEXT, $tester->getDisplay());
    }

    public function testTheHeldTasksFollowThePickOrderEachWithItsReason(): void
    {
        $this->reads->lists([Issues::task(3), Issues::task(10, ['intakt'], ['body' => 'Waits for #3']), Issues::task(11, ['intakt'], ['body' => 'Waits for #10'])]);

        $display = $this->show('alpha')->getDisplay();

        self::assertSame(<<<'TEXT'
            Pick order of project alpha:
              1. #3 Task 3
            Held tasks of project alpha:
              #10 Task 10: waits for #3
              #11 Task 11: waits for #10

            TEXT, $display);
    }

    public function testATaskCarryingOnlyReadyIsNeitherInThePickOrderNorAmongTheHeldTasks(): void
    {
        $this->reads->lists([Issues::task(7, ['ready']), Issues::task(8)]);

        $display = $this->show('alpha')->getDisplay();

        self::assertStringContainsString("  1. #8 Task 8\n", $display);
        self::assertStringNotContainsString('#7', $display);
    }

    public function testATaskCarryingTheLabelTheProjectNamesIsInThePickOrder(): void
    {
        $this->eligibilityLabel = 'build';
        $this->reads->lists([Issues::task(7, ['ready']), Issues::task(8, ['intakt']), Issues::task(9, ['build'])]);

        $display = $this->show('alpha')->getDisplay();

        self::assertSame("Pick order of project alpha:\n  1. #9 Task 9\nHeld tasks of project alpha:\n  no task is held\n", $display);
    }

    public function testAQueueWithoutTasksSaysThatNoTaskIsReadyOrHeld(): void
    {
        $this->reads->lists([Issues::task(7, ['ready'])]);

        $display = $this->show('alpha')->getDisplay();

        self::assertSame("Pick order of project alpha:\n  no task is ready\nHeld tasks of project alpha:\n  no task is held\n", $display);
    }

    public function testAShortListingPrintsNoOrderFailsAndLogsTheReason(): void
    {
        $tester = $this->show('alpha');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('The listing of project alpha came back short, so no order is shown; the log says why.', preg_replace('/\s+/', ' ', $tester->getErrorOutput()) ?? '');
        self::assertSame(['GitHub answered 502 to a read.'], $this->reasonsLogged());
    }

    public function testAProjectWithoutAWatchSectionGetsNoOrderAndFails(): void
    {
        $tester = $this->show('beta');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertSame(0, $this->reads->listings);
        self::assertCount(1, $this->reasonsLogged());
    }

    public function testIssueTextNeitherRestylesNorRewritesTheTerminal(): void
    {
        $task = Issues::task(4);
        $this->reads->lists([new ListedIssue(4, "<error>Fix</error>\e[2J now", $task->body, $task->labels, $task->author, $task->updatedAt, null, false)]);

        $display = $this->show('alpha')->getDisplay();

        self::assertStringContainsString("  1. #4 <error>Fix</error> [2J now\n", $display);
    }

    public function testUnicodeControlsAndDirectionOverridesInATitleAreBlankedWhilePrintableTextStays(): void
    {
        $task = Issues::task(4);
        $this->reads->lists([new ListedIssue(4, "Café \u{9B}2J clear, \u{202E}txt.exe\u{202C} next\u{85}line\u{2028}end", $task->body, $task->labels, $task->author, $task->updatedAt, null, false)]);

        $display = $this->show('alpha')->getDisplay();

        self::assertStringContainsString("  1. #4 Café  2J clear,  txt.exe  next line end\n", $display);
    }

    public function testATitleThatIsNotUtf8KeepsOnlyItsPrintableAscii(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed([new Task(4, "Fix \xC2 the \u{9B}2J byte", null, null)], []));

        $display = $this->show('alpha', $source)->getDisplay();

        self::assertStringContainsString("  1. #4 Fix ? the ??2J byte\n", $display);
        self::assertTrue(mb_check_encoding($display, 'UTF-8'));
    }

    public function testAHeldReasonHasItsControlsBlankedToo(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed([], [new HeldTask(new Task(2, 'Held', null, null), "waits\rfor\u{85}#1\u{9B}2J")]));

        $display = $this->show('alpha', $source)->getDisplay();

        self::assertStringContainsString("  #2 Held: waits for #1 2J\n", $display);
    }

    public function testNoControlSeparatorOrInvalidByteOfATitleOrHeldReasonReachesTheTerminal(): void
    {
        $hostile = "a\u{9B}b\u{85}c\u{202E}d\u{2028}e\u{2029}f\u{1B}g";
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed(
            [new Task(1, $hostile, null, null), new Task(2, $hostile."\xFF", null, null)],
            [new HeldTask(new Task(3, 'Held', null, null), $hostile), new HeldTask(new Task(4, 'Held', null, null), $hostile."\xFF")],
        ));

        $display = $this->show('alpha', $source)->getDisplay();

        self::assertTrue(mb_check_encoding($display, 'UTF-8'));
        foreach (["\u{9B}", "\u{85}", "\u{202E}", "\u{2028}", "\u{2029}", "\u{1B}", "\xFF"] as $character) {
            self::assertStringNotContainsString($character, $display);
        }
        self::assertStringContainsString("  1. #1 a b c d e f g\n", $display);
        self::assertStringContainsString("  #3 Held: a b c d e f g\n", $display);
    }

    public function testBothHeadingsPrintTheProjectNameAsConfigured(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed([], []));

        $display = $this->show('alpha<info>beta</info>', $source)->getDisplay();

        self::assertStringContainsString("Pick order of project alpha<info>beta</info>:\n", $display);
        self::assertStringContainsString("Held tasks of project alpha<info>beta</info>:\n", $display);
    }

    public function testTheShortListingErrorPrintsTheProjectNameAsConfigured(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::incomplete());

        $error = $this->show('alpha<info>beta</info>', $source)->getErrorOutput();

        self::assertStringContainsString('The listing of project alpha<info>beta</info> came back short', preg_replace('/\s+/', ' ', $error) ?? '');
    }

    public function testNoControlSeparatorOrInvalidByteOfTheProjectNameReachesTheShortListingError(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::incomplete());

        $error = $this->show("alpha\u{1B}b\u{9B}c\u{85}d\u{202E}e\u{2028}f\xFFg", $source)->getErrorOutput();

        self::assertTrue(mb_check_encoding($error, 'UTF-8'));
        foreach (["\u{1B}", "\u{9B}", "\u{85}", "\u{202E}", "\u{2028}", "\xFF"] as $character) {
            self::assertStringNotContainsString($character, $error);
        }
    }

    public function testNoControlOfTheProjectNameReachesTheHeadingsOrTheShortListingError(): void
    {
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed([], []), WorkQueue::incomplete());

        $display = $this->show("alpha\u{9B}\u{202E}beta", $source)->getDisplay();
        $error = $this->show("alpha\u{9B}\u{202E}beta", $source)->getErrorOutput();

        self::assertStringNotContainsString("\u{9B}\u{202E}", $display);
        self::assertStringNotContainsString("\u{9B}\u{202E}", $error);
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->store = new IntakeStore($entities);
        $this->reads = new RecordedIssueReads();
        $this->logger = new BufferingLogger();
        $this->ledger = new InMemoryLedger();
        $this->closes = new RecordedTaskCloses();
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
        parent::tearDown();
    }

    private function show(string $project, ?WorkSource $source = null): CommandTester
    {
        $application = new Application();
        $application->addCommand(new ShowQueueCommand($source ?? $this->source()));
        $tester = new CommandTester($application->find('intakt:queue:show'));
        $tester->execute(['project' => $project], ['capture_stderr_separately' => true]);

        return $tester;
    }

    // Every account a writer and every history as listed, so only the labels, the waits and the pull requests steer the order.
    private function source(): GitHubWorkSource
    {
        $histories = self::createStub(IssueHistories::class);
        $histories->method('of')->willReturnCallback(function (string $project, int $number): IssueHistory {
            $listed = $this->reads->lastListed[$number];

            return new IssueHistory($listed->author, array_map(static fn (string $label): LabelApplication => new LabelApplication($label, 'ana'), [...$listed->labels]), $listed->body, $listed->labels);
        });
        $accounts = self::createStub(SteeringAccounts::class);
        $accounts->method('steers')->willReturn(true);
        $references = new IssueReferences();
        $umbrellas = new RecordedSplitUmbrellas($this->ledger);
        $listing = new CompleteListing($this->reads, $histories, $accounts, $this->store, new EligibilityLabels(new ProjectEligibilityLabel('alpha', $this->eligibilityLabel)), $references, $this->logger, $umbrellas);
        $parts = self::createStub(TaskParts::class);
        $parts->method('isFiledPartOf')->willReturn(true);

        $pullRequests = new PullRequestsOfTasks(new RecordedPullRequestBranches($this->reads), $histories, $accounts, $references);
        $openWork = new OpenWorkOfPlan($histories, $accounts, $references, self::createStub(IssueCommentReads::class), self::createStub(MilestoneReads::class), $umbrellas, self::createStub(ConfiguredRepositories::class), $pullRequests);

        return new GitHubWorkSource($listing, new SteeringCheck($histories, $accounts, $references), $this->store, $pullRequests, $openWork, $this->logger, new UmbrellaClosing($umbrellas, $parts, $this->closes, $this->logger), ChangesOfRecordedBranches::kindsOf(), new FollowUpFiling($parts, self::createStub(OutgoingTextScan::class)));
    }

    /**
     * @return list<mixed>
     */
    private function reasonsLogged(): array
    {
        return array_values(array_map(static fn (mixed $record): mixed => is_array($record) && is_array($record[2] ?? null) ? $record[2]['reason'] ?? null : null, $this->logger->cleanLogs()));
    }
}
