<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\ReviewerForLoop\UseCase\TaskReport;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\ReviewerForLoop\Domain\TaskHandOver;
use Intakt\Core\ReviewerForLoop\Domain\TaskOutcomes;
use Intakt\Core\ReviewerForLoop\Domain\TaskReport;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerTaskEvents;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerTaskReport;
use Intakt\Core\ReviewerForLoop\Infrastructure\RecordedMoment;
use Intakt\Core\ReviewerForLoop\Infrastructure\TaskEvent;
use Intakt\Core\ReviewerForLoop\UseCase\TaskReport\FiguresInWords;
use Intakt\Core\ReviewerForLoop\UseCase\TaskReport\LoopSection;
use Intakt\Core\ReviewerForLoop\UseCase\TaskReport\TaskReportCommand;
use Intakt\Core\ReviewerForLoop\UseCase\TaskReport\TaskReportInput;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\IssueNumbers;
use Intakt\Plugin\Forge\Contract\PastPullRequest;
use Intakt\Plugin\Forge\Contract\PastPullRequests;
use Intakt\Plugin\Forge\Contract\PullRequestHistory;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\ReviewerForLoop\Infrastructure\RecordedMerges;
use Intakt\Tests\Support\ConsoleDisplay;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

// On the container and the install's own database, because the times come from the stored rows and a pull request finds its task through the build rows of an earlier week.
#[Group('persistence')]
#[CoversClass(TaskReportCommand::class)]
#[CoversClass(TaskReportInput::class)]
#[CoversClass(LoopSection::class)]
#[CoversClass(FiguresInWords::class)]
#[UsesClass(LedgerTaskReport::class)]
#[UsesClass(LedgerTaskEvents::class)]
#[UsesClass(TaskEvent::class)]
#[UsesClass(TaskReport::class)]
#[UsesClass(TaskOutcomes::class)]
#[UsesClass(TaskHandOver::class)]
#[UsesClass(Week::class)]
#[UsesClass(RecordedMoment::class)]
#[UsesClass(ConsoleDisplay::class)]
final class TaskReportOnSqliteTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string CHANGE = 'https://github.com/acme/alpha/pull/7';
    private const string LOOP_CHANGE = 'https://github.com/acme/alpha/pull/9';

    public function testTheRecordedLedgerAndForgePrintEachMeasurePerTask(): void
    {
        $this->forge(new RecordedMerges([self::CHANGE => '2026-12-16T10:00:00Z']));
        $this->at('2026-12-10T10:00:00Z');
        $this->call('call-1', ['task' => '42'], ['prompt' => 90, 'completion' => 10]);
        $this->step(['task' => '42', 'run' => 'run-1', 'step' => 'clone']);
        $this->step(['task' => '42', 'run' => 'run-1', 'step' => 'build_job', 'usage' => $this->usage(500)]);
        $this->step(['task' => '42', 'run' => 'run-1', 'step' => 'pull_request', 'change' => self::CHANGE]);
        $this->row(LedgerEventKind::ReviewStarted, ['round' => 'round-1', 'change' => self::CHANGE]);
        $this->call('call-2', ['round' => 'round-1'], ['prompt' => 1000, 'completion' => 200, 'remaining' => 98765, 'remaining_minute' => 4321]);
        $this->at('2026-12-15T10:00:00Z');
        $this->row(LedgerEventKind::ReworkAccepted, ['change' => self::CHANGE, 'run' => '1']);
        $this->step(['task' => '42', 'run' => 'run-2', 'step' => 'clone']);
        $this->step(['task' => '42', 'run' => 'run-2', 'step' => 'build_job', 'outcome' => 'failed', 'failure' => 'usage limit reached, resets at 18:00', 'usage' => $this->usage(200)]);
        $this->row(LedgerEventKind::ReviewCyclesHandedOver, ['change' => self::CHANGE, 'cause' => 'review_cycles', 'cycles' => 5, 'limit' => 5]);
        $this->step(['task' => '51', 'step' => 'clone']);
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '51', 'cause' => 'review_budget']);
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '60', 'cause' => 'review_budget']);

        $tester = $this->report(['--until' => '2026-12-21T00:00:00Z']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        // The whole output, so no limit, remaining count, reset time or failure text of the rows above can be in it.
        self::assertSame(<<<'TEXT'
            Tasks of project alpha, week from 2026-12-14T00:00:00Z to 2026-12-21T00:00:00Z
             ------ -------- ------------ --------------------- ----------------- --------
              task   builds   send-backs   hand-overs by cause   cycles to merge   tokens
             ------ -------- ------------ --------------------- ----------------- --------
              #42    1        1            review_cycles 1       2                 2000
              #51    1        0            review_budget 1       -                 -
              #60    0        0            review_budget 1       -                 -
             ------ -------- ------------ --------------------- ----------------- --------

            tasks: 3; builds: 2; send-backs: 1; hand-overs: 3
            hand-overs by cause: review_budget 2, review_cycles 1
            merged tasks: 1; cycles to merge per merged task: 2.0; tokens per merged task: 2000

            TEXT, implode("\n", array_map(rtrim(...), explode("\n", $tester->getDisplay()))));
    }

    public function testATokenCountThatIsAMinimumSaysSo(): void
    {
        $this->forge(new RecordedMerges([self::CHANGE => '2026-12-16T10:00:00Z']));
        $this->at('2026-12-15T10:00:00Z');
        $this->step(['task' => '42', 'step' => 'build_job', 'usage' => $this->usage(500)]);
        $this->step(['task' => '42', 'step' => 'build_job', 'usage' => ['reading' => 'malformed']]);
        $this->step(['task' => '42', 'step' => 'pull_request', 'change' => self::CHANGE]);

        self::assertStringContainsString('cycles to merge per merged task: 1.0; tokens per merged task: at least 500', $this->report(['--until' => '2026-12-21T00:00:00Z'])->getDisplay());
    }

    public function testARateLimitedForgeFailsTheReportWithoutTheResetTime(): void
    {
        $this->failingForge(new ForgeRateLimited(new DateTimeImmutable('2026-12-21T18:47:00Z')));

        $tester = $this->report();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('GitHub accepts no more reads for now, so the merges cannot be read. Run the report again later.'));
        self::assertStringNotContainsString('18:47', $tester->getDisplay());
    }

    public function testAFailedForgeReadFailsTheReportInsteadOfPrintingAPartOfIt(): void
    {
        $this->failingForge(new ForgeReadFailed('GitHub could not be reached.'));

        $tester = $this->report();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('Cannot read which pull requests were merged: GitHub could not be reached.'));
        self::assertStringNotContainsString('Tasks of project', $tester->getDisplay());
    }

    public function testAPullRequestTheRepositoryDoesNotHoldIsNamedAsNotCounted(): void
    {
        $this->forge(new RecordedMerges());
        $this->at('2026-12-10T10:00:00Z');
        $this->step(['task' => '42', 'step' => 'pull_request', 'change' => self::CHANGE]);

        self::assertStringContainsString("pull requests not found in the project's repository, left out of the merges, cycles and review tokens: 1", $this->report(['--until' => '2026-12-21T00:00:00Z'])->getDisplay());
    }

    public function testWithoutAnEndTheWeekIsTheSevenDaysBeforeNow(): void
    {
        $this->at('2026-12-13T23:59:59Z');
        $this->step(['task' => '41', 'step' => 'clone']);
        $this->at('2026-12-14T00:00:00Z');
        $this->step(['task' => '42', 'step' => 'clone']);
        $this->at('2026-12-21T00:00:00Z');
        $this->step(['task' => '43', 'step' => 'clone']);

        $display = $this->report()->getDisplay();

        self::assertStringContainsString('week from 2026-12-14T00:00:00Z to 2026-12-21T00:00:00Z', $display);
        self::assertStringContainsString('tasks: 1; builds: 1; send-backs: 0; hand-overs: 0', $display);
        self::assertStringContainsString('hand-overs by cause: none', $display);
        self::assertStringContainsString('merged tasks: 0; cycles to merge per merged task: -; tokens per merged task: -', $display);
        self::assertStringContainsString('#42', $display);
    }

    public function testAWeekWithoutEventsSaysSoAndSucceeds(): void
    {
        $tester = $this->report(['--until' => '2026-12-21T00:00:00Z']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('No build, send-back, hand-over or merge of a task falls in this week.', $tester->getDisplay());
    }

    public function testAnEndOfTheWeekThatIsNoMomentIsRefused(): void
    {
        $tester = $this->report(['--until' => '2026-02-30T00:00:00Z']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('Cannot read the end of the week 2026-02-30T00:00:00Z.'));
    }

    public function testWithTheOtherLoopsAccountEachMeasureIsPrintedForBothSides(): void
    {
        $this->forge(new RecordedMerges([self::CHANGE => '2026-12-16T10:00:00Z']));
        $this->history(
            $this->pastPull(12, new IssueNumbers(83)),
            $this->pastPull(11, new IssueNumbers()),
            $this->pastPull(10, new IssueNumbers(82), ['author' => 'a-person']),
            $this->pastPull(9, new IssueNumbers(81), ['merged' => '2026-12-17T10:00:00Z']),
        );
        $this->at('2026-12-15T10:00:00Z');
        $this->step(['task' => '42', 'run' => 'run-1', 'step' => 'clone']);
        $this->step(['task' => '42', 'run' => 'run-1', 'step' => 'build_job', 'usage' => $this->usage(500)]);
        $this->step(['task' => '42', 'run' => 'run-1', 'step' => 'pull_request', 'change' => self::CHANGE]);
        $this->round('a1', 'changes');
        $this->row(LedgerEventKind::HeadRed, ['change' => self::LOOP_CHANGE, 'head' => 'a1', 'reason' => 'usage limit reached, resets at 18:00']);
        $this->call('call-1', ['round' => 'round-a1'], ['prompt' => 3000, 'completion' => 200, 'remaining' => 98765, 'remaining_minute' => 4321]);
        $this->round('b2', 'approve');
        $this->call('call-2', ['round' => 'round-b2'], ['prompt' => 900, 'completion' => 100]);
        $this->row(LedgerEventKind::ReviewCyclesHandedOver, ['change' => self::LOOP_CHANGE, 'head' => 'b2', 'cause' => 'review_cycles', 'cycles' => 5, 'limit' => 5]);
        $this->row(LedgerEventKind::HeadSplitRequested, ['change' => 'https://github.com/acme/alpha/pull/12', 'head' => 'c3', 'characters' => 700001, 'limit' => 600000]);

        $tester = $this->report(['--until' => '2026-12-21T00:00:00Z', '--loop' => 'Loop[bot]']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        // The whole output, so no limit or reset time of the rows above can be in it.
        self::assertSame(<<<'TEXT'
            Tasks of project alpha, week from 2026-12-14T00:00:00Z to 2026-12-21T00:00:00Z
             ------ -------- ------------ --------------------- ----------------- --------
              task   builds   send-backs   hand-overs by cause   cycles to merge   tokens
             ------ -------- ------------ --------------------- ----------------- --------
              #42    1        0            none                  1                 500
             ------ -------- ------------ --------------------- ----------------- --------

            tasks: 1; builds: 1; send-backs: 0; hand-overs: 0
            hand-overs by cause: none
            merged tasks: 1; cycles to merge per merged task: 1.0; tokens per merged task: 500

            Tasks of the other loop, same week
             ------ ------------ -------------- -------------------------- ----------------- ---------------
              task   builds       send-backs     hand-overs by cause        cycles to merge   tokens
             ------ ------------ -------------- -------------------------- ----------------- ---------------
              #81    at least 2   1              at least review_cycles 1   2                 at least 4200
              #83    at least 1   not recorded   at least split_tier 1      -                 -
             ------ ------------ -------------- -------------------------- ----------------- ---------------

            Intakt and the other loop
             --------------------------------- -------- ----------------------------------------
              measure                           Intakt   other loop
             --------------------------------- -------- ----------------------------------------
              tasks                             1        2
              builds                            1        at least 3
              send-backs                        0        at least 1
              hand-overs by cause               none     at least review_cycles 1, split_tier 1
              merged tasks                      1        1
              cycles to merge per merged task   1.0      2.0
              tokens per merged task            500      at least 4200
             --------------------------------- -------- ----------------------------------------

            The other loop's send-backs are the heads Intakt's review or a failed CI run sent back and a newer head followed.
            Its hand-overs are those Intakt recorded on its pull requests, and its tokens those of Intakt's reviews that counted for it. What the loop itself handed over or used is not in them.
            "not recorded" means that this report finds the figure neither in the ledger nor in GitHub's list of pull requests.
            pull requests of the other loop that close no issue, left out: 1

            TEXT, implode("\n", array_map(rtrim(...), explode("\n", $tester->getDisplay()))));
    }

    public function testALoopWithoutARecordedHandOverOrReviewCallShowsBothAsNotRecorded(): void
    {
        $this->history($this->pastPull(9, new IssueNumbers(81), ['merged' => '2026-12-17T10:00:00Z']));

        $lines = $this->linesOfTheLoopReport();

        self::assertContains('#81 at least 1 not recorded not recorded at least 1 not recorded', $lines);
        self::assertContains('hand-overs by cause none not recorded', $lines);
        self::assertContains('tokens per merged task - not recorded', $lines);
    }

    public function testAnAverageOfTokensThatIsOnlyAMinimumIsRoundedDown(): void
    {
        $merged = ['merged' => '2026-12-17T10:00:00Z'];
        $this->history($this->pastPull(10, new IssueNumbers(82), $merged), $this->pastPull(9, new IssueNumbers(81), $merged));
        $this->at('2026-12-15T10:00:00Z');
        $this->round('a1', 'approve');
        $this->call('call-1', ['round' => 'round-a1'], ['prompt' => 2, 'completion' => 1]);

        self::assertContains('tokens per merged task - at least 1', $this->linesOfTheLoopReport());
    }

    public function testAnIncompleteListingPrintsTheMergedTasksCyclesAndTokensAsNotRecorded(): void
    {
        $this->listing(new PastPullRequests([$this->pastPull(9, new IssueNumbers(81), ['merged' => '2026-12-17T10:00:00Z'])], false));

        $lines = $this->linesOfTheLoopReport();

        self::assertContains('#81 at least 1 not recorded not recorded not recorded not recorded', $lines);
        self::assertContains('merged tasks 0 not recorded', $lines);
        self::assertContains('cycles to merge per merged task - not recorded', $lines);
        self::assertContains('tokens per merged task - not recorded', $lines);
        self::assertContains('GitHub lists more pull requests than this report reads, so the oldest ones are missing and the merged tasks cannot be told.', $lines);
    }

    public function testAWeekWithoutALoopTaskSaysSoAndStillPrintsBothSides(): void
    {
        $this->history();

        $lines = $this->linesOfTheLoopReport();

        self::assertContains('No pull request of a task was opened, sent back, handed over or merged in this week.', $lines);
        self::assertContains('tasks 0 0', $lines);
        self::assertContains('builds 0 not recorded', $lines);
        self::assertContains('send-backs 0 0', $lines);
        self::assertContains('merged tasks 0 0', $lines);
        self::assertContains('cycles to merge per merged task - -', $lines);
        self::assertContains('tokens per merged task - -', $lines);
    }

    public function testAnAverageOfCyclesThatIsOnlyAMinimumIsRoundedDown(): void
    {
        $merged = ['merged' => '2026-12-17T10:00:00Z'];
        $this->history(
            $this->pastPull(15, new IssueNumbers(83), $merged),
            $this->pastPull(14, new IssueNumbers(82), $merged),
            $this->pastPull(13, new IssueNumbers(82)),
            $this->pastPull(12, new IssueNumbers(81), $merged),
            $this->pastPull(11, new IssueNumbers(81)),
        );

        $lines = $this->linesOfTheLoopReport();

        self::assertContains('merged tasks 0 3', $lines);
        // Five cycles of three tasks are 1.67 each, and 1.7 would promise more than is known.
        self::assertContains('cycles to merge per merged task - at least 1.6', $lines);
    }

    public function testARateLimitedListingFailsTheReportWithoutTheResetTime(): void
    {
        $history = self::createStub(PullRequestHistory::class);
        $history->method('of')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-21T18:47:00Z')));
        self::getContainer()->set(PullRequestHistory::class, $history);

        $tester = $this->report(['--loop' => 'loop[bot]']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringNotContainsString('18:47', $tester->getDisplay());
        self::assertStringNotContainsString('Tasks of project', $tester->getDisplay());
    }

    public function testABlankAccountOfTheOtherLoopIsRefused(): void
    {
        $tester = $this->report(['--loop' => ' ']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('Name the account that opens the other loop\'s pull requests.'));
    }

    protected function setUp(): void
    {
        $this->at('2026-12-21T00:00:00Z');
        EmptyDatabase::rowsIn(self::getContainer());
    }

    private function forge(PullRequestStates $forge): void
    {
        self::getContainer()->set(PullRequestStates::class, $forge);
    }

    /**
     * @param array{author?: string, merged?: string} $about
     */
    private function pastPull(int $number, IssueNumbers $closes, array $about = []): PastPullRequest
    {
        $opened = RecordedMoment::parse('2026-12-15T09:00:00Z');
        $merged = RecordedMoment::parse($about['merged'] ?? '');
        self::assertNotNull($opened);

        return new PastPullRequest(new ChangeId('https://github.com/acme/alpha/pull/'.$number), $about['author'] ?? 'loop[bot]', $closes, $opened, $merged, $merged);
    }

    private function history(PastPullRequest ...$pulls): void
    {
        $this->listing(new PastPullRequests(array_values($pulls), true));
    }

    private function listing(PastPullRequests $listed): void
    {
        $history = self::createStub(PullRequestHistory::class);
        $history->method('of')->willReturn($listed);
        self::getContainer()->set(PullRequestHistory::class, $history);
    }

    // Whole lines, so one row is not found inside another, with single spaces, because the padding of a table says nothing about a figure.
    /**
     * @return list<string>
     */
    private function linesOfTheLoopReport(): array
    {
        $tester = $this->report(['--until' => '2026-12-21T00:00:00Z', '--loop' => 'loop[bot]']);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());

        return array_map(
            static fn (string $line): string => trim((string) preg_replace('/ +/', ' ', $line)),
            explode("\n", $tester->getDisplay()),
        );
    }

    private function round(string $head, string $decision): void
    {
        $round = ['round' => 'round-'.$head, 'change' => self::LOOP_CHANGE];
        $this->row(LedgerEventKind::ReviewStarted, $round + ['reviewers' => 1, 'number' => 1, 'task' => '', 'quorum' => 'all']);
        $this->row(LedgerEventKind::RoundQueued, $round + ['head' => $head]);
        $this->row(LedgerEventKind::VerdictReceived, $round + ['reviewer' => 'r1', 'role' => 'correctness', 'tier' => 'standard', 'decision' => $decision, 'findings' => 0, 'mode' => 'reviewer-for-loop']);
        $this->row(LedgerEventKind::JudgeDone, $round + ['act' => [], 'follow_ups' => [], 'findings' => []]);
    }

    private function failingForge(ForgeRateLimited|ForgeReadFailed $failure): void
    {
        $forge = self::createStub(PullRequestStates::class);
        $forge->method('mergedAt')->willThrowException($failure);
        $this->forge($forge);
        $this->at('2026-12-15T10:00:00Z');
        $this->step(['task' => '42', 'step' => 'pull_request', 'change' => self::CHANGE]);
        $this->at('2026-12-21T00:00:00Z');
    }

    private function at(string $moment): void
    {
        self::mockTime($moment);
    }

    /**
     * @param array<string, string> $about
     * @param array<string, int>    $usage
     */
    private function call(string $call, array $about, array $usage): void
    {
        $this->row(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'started', ...$about]);
        $this->row(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'settled', 'usages' => [$usage]]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function step(array $fields): void
    {
        $this->row(LedgerEventKind::BuildStepEnded, ['outcome' => 'passed', ...$fields]);
    }

    /**
     * @return array<string, int|string>
     */
    private function usage(int $tokens): array
    {
        return ['reading' => 'read', 'input_tokens' => $tokens, 'output_tokens' => 0, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function row(LedgerEventKind $kind, array $fields): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $appended = $ledger->append(new LedgerEvent($kind, json_encode(['project' => 'alpha', ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
        self::assertTrue($appended->succeeded(), (string) $appended->failure);
    }

    /**
     * @param array<string, string> $options
     */
    private function report(array $options = []): CommandTester
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('intakt:reviewer-for-loop:task-report'));
        $tester->execute(['project' => 'alpha', ...$options]);

        return $tester;
    }
}
