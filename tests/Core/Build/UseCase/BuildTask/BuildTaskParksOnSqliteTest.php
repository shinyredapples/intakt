<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Budget\Contract\WeeklyBuildShares;
use Intakt\Core\Budget\Contract\WeeklyUseMeter;
use Intakt\Core\Build\Contract\AutomatedBuilds;
use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\BuildFacts;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\Decisions;
use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Contract\SplitUmbrellas;
use Intakt\Core\Build\Contract\TaskKind;
use Intakt\Core\Build\Contract\TierChoice;
use Intakt\Core\Build\Contract\TierReason;
use Intakt\Core\Build\Contract\UmbrellaTasks;
use Intakt\Core\Build\Domain\BugPart;
use Intakt\Core\Build\Domain\BugReport;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildObservation;
use Intakt\Core\Build\Domain\BuildProgress;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\BuildWatch;
use Intakt\Core\Build\Domain\CommandShape;
use Intakt\Core\Build\Domain\ContextFigures;
use Intakt\Core\Build\Domain\ContextReading;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Build\Domain\GatesAtOnce;
use Intakt\Core\Build\Domain\GatesByDefault;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Build\Domain\SessionLog;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\ToolLabel;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\UseCase\BuildTask\AskedQuestion;
use Intakt\Core\Build\UseCase\BuildTask\BuildChangeSize;
use Intakt\Core\Build\UseCase\BuildTask\BuildLogin;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskCommand;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskInput;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskOutcome;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\EarlierBuildJobs;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\FileBuildRemainder;
use Intakt\Core\Build\UseCase\BuildTask\HandBackCheck;
use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\BuildTask\OpenPullRequestOfTask;
use Intakt\Core\Build\UseCase\BuildTask\ParkedTasks;
use Intakt\Core\Build\UseCase\BuildTask\PrePushCheck;
use Intakt\Core\Build\UseCase\BuildTask\PullRequestStep;
use Intakt\Core\Build\UseCase\BuildTask\PullRequestTextCheck;
use Intakt\Core\Build\UseCase\BuildTask\PushRemoteCheck;
use Intakt\Core\Build\UseCase\BuildTask\PushStep;
use Intakt\Core\Build\UseCase\BuildTask\TaskAdmission;
use Intakt\Core\Build\UseCase\BuildTask\WeeklyShareOfBuild;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobEndFailed;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobObserver;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Build\UseCase\RunBuildJob\BundleTrees;
use Intakt\Core\Build\UseCase\RunBuildJob\ChangedFiles;
use Intakt\Core\Build\UseCase\RunBuildJob\IsolatedSessionLog;
use Intakt\Core\Build\UseCase\RunBuildJob\RecordedBuildStops;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\RunningBuildWatch;
use Intakt\Core\Build\UseCase\RunBuildJob\StrippedBlobs;
use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\GitStream;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckJobs;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBackChecks;
use Intakt\Core\HandBack\Contract\HandBackRefusal;
use Intakt\Core\HandBack\Contract\PullRequestTextRound;
use Intakt\Core\HandBack\Contract\RefusedHandBack;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use Intakt\Tests\Core\Build\OneLogin;
use Intakt\Tests\Core\Build\ScriptedJobRunner;
use Intakt\Tests\Core\Build\WatchedBuildScriptRunner;
use Intakt\Tests\Core\HandBack\BuildHistory;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// On the install's own database, because the parked row and the asked step share its transaction while the earlier steps go through the same ledger; a stopped job's row is read back from the same table.
#[Group('persistence')]
#[CoversClass(BuildTask::class)]
#[UsesClass(TaskAdmission::class)]
#[UsesClass(OpenPullRequestOfTask::class)]
#[CoversClass(BuildTaskOutcome::class)]
#[CoversClass(BuildTaskCommand::class)]
#[UsesClass(BuildTaskInput::class)]
#[UsesClass(BuildTaskRequest::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(AskedQuestion::class)]
#[UsesClass(EndedStep::class)]
#[UsesClass(EarlierBuildJobs::class)]
#[UsesClass(ParkedTasks::class)]
#[UsesClass(PushRemoteCheck::class)]
#[UsesClass(ParkedTaskRecord::class)]
#[UsesClass(BuildQuestion::class)]
#[UsesClass(BugReport::class)]
#[UsesClass(BugPart::class)]
#[UsesClass(TaskKind::class)]
#[UsesClass(HandBackCheck::class)]
#[UsesClass(BuildChangeSize::class)]
#[UsesClass(HandBackFile::class)]
#[UsesClass(PrePushCheck::class)]
#[UsesClass(PullRequestTextCheck::class)]
#[UsesClass(PushStep::class)]
#[UsesClass(PullRequestStep::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(EventRecord::class)]
#[UsesClass(Issues::class)]
#[UsesClass(ScriptedJobRunner::class)]
#[UsesClass(RunBuildJob::class)]
#[UsesClass(RecordedBuildStops::class)]
#[UsesClass(BuildLogin::class)]
#[UsesClass(WeeklyShareOfBuild::class)]
#[UsesClass(OneLogin::class)]
#[UsesClass(BuildJobEndFailed::class)]
#[UsesClass(BuildLimits::class)]
#[UsesClass(BuildJobObserver::class)]
#[UsesClass(BundleTrees::class)]
#[UsesClass(GitStream::class)]
#[UsesClass(ChangedFiles::class)]
#[UsesClass(StrippedBlobs::class)]
#[UsesClass(BuildJob::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(BuildVerdict::class)]
#[UsesClass(BuildBrief::class)]
#[UsesClass(DeveloperPrompt::class)]
#[UsesClass(GatesAtOnce::class)]
#[UsesClass(GatesByDefault::class)]
#[UsesClass(Fence::class)]
#[UsesClass(PromptCut::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(PhpGate::class)]
#[UsesClass(BuildFacts::class)]
#[UsesClass(TierChoice::class)]
#[UsesClass(JobSpec::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobInput::class)]
#[UsesClass(JobLimits::class)]
#[UsesClass(JobEgress::class)]
#[UsesClass(JobResult::class)]
#[UsesClass(JobEnd::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(IsolatedSessionLog::class)]
#[UsesClass(SessionLog::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(UsageReading::class)]
#[UsesClass(RunningBuildWatch::class)]
#[UsesClass(BuildStopRule::class)]
#[UsesClass(BuildWatch::class)]
#[UsesClass(BuildProgress::class)]
#[UsesClass(BuildObservation::class)]
#[UsesClass(ContextFigures::class)]
#[UsesClass(ContextReading::class)]
#[UsesClass(ToolLabel::class)]
#[UsesClass(CommandShape::class)]
final class BuildTaskParksOnSqliteTest extends KernelTestCase
{
    private const string SCRIPT = __DIR__.'/../../../../../docker/job/build.sh';
    private const string PRECHECK = __DIR__.'/../../../../../docker/job/precheck.sh';

    private const string QUESTION = '{"question":"PLANT-question: keep the old flag?","choices":["keep it","drop it"],"recommendation":"drop it"}';

    // An empty build.log holds no CLI result, so the job's usage is unknown and never zero.
    private const string NOT_REPORTED = '"usage":{"reading":"not_reported","input_tokens":null,"output_tokens":null,"cache_read_input_tokens":null,"cache_creation_input_tokens":null}';

    private string $folder = '';

    private RecordedBuildStops $stops;

    private MockClock $clock;

    private BuildLimits $limits;

    private CheckJobs $checkJobs;

    public function testABuildJobThatEndsWithAQuestionParksTheTaskWithItsAskedStepAndRunsNoLaterStep(): void
    {
        $outcome = $this->buildTask()->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        self::assertSame([BuildStep::BuildJob, null, true], [$outcome->last, $outcome->failure, $outcome->parked()]);
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone], $outcome->passedSteps());
        self::assertSame(
            [['project' => 'alpha', 'task' => 7, 'question' => '"PLANT-question: keep the old flag?"', 'recommendation' => '"drop it"']],
            array_map(static fn (array $row): array => [...$row, 'task' => is_numeric($row['task']) ? (int) $row['task'] : $row['task']], $this->connection()->fetchAllAssociative('SELECT project, task, question, recommendation FROM build_parked_task')),
        );
        $payloads = array_map(static fn (mixed $payload): string => is_string($payload) ? $payload : '', $this->connection()->fetchFirstColumn('SELECT payload FROM ledger_event ORDER BY position'));
        $run = 1 === preg_match('/"run":"([0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})"/', $payloads[0] ?? '', $match) ? $match[1] : 'no run';
        self::assertSame(
            [
                ['build_step_ended', '{"project":"alpha","task":"7","run":"'.$run.'","step":"task","outcome":"passed","failure":null,"stop_cause":null,"usage":null}'],
                ['build_step_ended', '{"project":"alpha","task":"7","run":"'.$run.'","step":"mirror","outcome":"passed","failure":null,"stop_cause":null,"usage":null}'],
                ['build_step_ended', '{"project":"alpha","task":"7","run":"'.$run.'","step":"clone","outcome":"passed","failure":null,"stop_cause":null,"usage":null}'],
                ['build_step_ended', '{"project":"alpha","task":"7","run":"'.$run.'","step":"build_job","outcome":"asked","failure":null,"stop_cause":null,"cause":"question",'.self::NOT_REPORTED.'}'],
                ['task_parked', '{"project":"alpha","task":"7","run":"'.$run.'"}'],
            ],
            array_map(array_values(...), $this->connection()->fetchAllAssociative('SELECT kind, payload FROM ledger_event ORDER BY position')),
        );
        self::assertSame([], glob($this->folder.'/hand-backs/*'));
    }

    public function testTheCommandPrintsThePassedStepsAndTheParkedLineButNeverTheQuestion(): void
    {
        $application = new Application();
        $application->addCommand(new BuildTaskCommand($this->buildTask()));
        $tester = new CommandTester($application->find('intakt:build:task'));

        $tester->execute(['project' => 'alpha', 'issue' => '7', '--remote' => 'remote', '--branch' => 'feat/task', '--directory' => $this->folder.'/clone', '--image' => 'intakt-job-alpha:1']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString("task passed\nmirror passed\nclone passed\ntitle Task 7", $tester->getDisplay());
        self::assertStringContainsString('build_job asked: the task is parked until its question is answered', $tester->getDisplay());
        self::assertStringNotContainsString('build_job passed', $tester->getDisplay());
        self::assertStringNotContainsString('PLANT', $tester->getDisplay());
    }

    public function testABugTaskWithAMissingPartIsParkedWithAQuestionNamingItAndRunsNoBuildJob(): void
    {
        $task = Issues::task(7, ['intakt', 'bug'], ['body' => "**When:** open the page\n**Today:** it fails\n**Expected:** it loads"]);

        $outcome = $this->buildTask($task)->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        self::assertSame([BuildStep::BuildJob, null, true], [$outcome->last, $outcome->failure, $outcome->parked()]);
        self::assertSame([BuildStep::Task, BuildStep::Mirror, BuildStep::Clone], $outcome->passedSteps());
        // The scripted job would have asked another question, so this one proves the job never ran.
        self::assertStringContainsString('missing: Must keep working.', $this->question());
        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' ORDER BY position DESC LIMIT 1");
        self::assertIsString($payload);
        self::assertStringContainsString('"step":"build_job","outcome":"asked","failure":null,"stop_cause":null,"cause":"question","usage":null}', $payload);
    }

    public function testTheUsageInTheSessionLogIsStoredInTheBuildJobLedgerRow(): void
    {
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::USAGE, "PLANT-noise\n".'{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1200,"output_tokens":340,"cache_read_input_tokens":56000,"cache_creation_input_tokens":7800}}}'."\n");

        (void) $this->buildTask()->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' ORDER BY position DESC LIMIT 1");
        self::assertIsString($payload);
        self::assertStringEndsWith('"step":"build_job","outcome":"asked","failure":null,"stop_cause":null,"cause":"question","usage":{"reading":"read","input_tokens":1200,"output_tokens":340,"cache_read_input_tokens":56000,"cache_creation_input_tokens":7800}}', $payload);
        self::assertStringNotContainsString('PLANT', $payload);
    }

    public function testAQuestionHoldingTheLoginKeepsTheJobsUsageInTheFailedBuildJobLedgerRow(): void
    {
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::QUESTION, str_replace('PLANT-question', OneLogin::TOKEN, self::QUESTION));
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::USAGE, '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1200,"output_tokens":340,"cache_read_input_tokens":56000,"cache_creation_input_tokens":7800}}}'."\n");

        $outcome = $this->buildTask()->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        self::assertSame([BuildStep::BuildJob, AskedQuestion::HOLDS_LOGIN, false], [$outcome->last, $outcome->failure, $outcome->parked()]);
        self::assertSame([], $this->connection()->fetchAllAssociative('SELECT task FROM build_parked_task'));
        $payload = $this->connection()->fetchOne('SELECT payload FROM ledger_event ORDER BY position DESC LIMIT 1');
        self::assertIsString($payload);
        self::assertStringEndsWith('"step":"build_job","outcome":"failed","failure":"'.AskedQuestion::HOLDS_LOGIN.'","stop_cause":null,"usage":{"reading":"read","input_tokens":1200,"output_tokens":340,"cache_read_input_tokens":56000,"cache_creation_input_tokens":7800}}', $payload);
        self::assertStringNotContainsString('PLANT', $payload);
    }

    public function testTheContextFiguresAJobThatAsksHandsBackAreStoredInTheAskedBuildJobLedgerRow(): void
    {
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::CONTEXT, "first_turn 32104\nresults 2 900\nlargest 600 Bash bin/check\nlargest 300 Read -\n");

        (void) $this->buildTask()->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' ORDER BY position DESC LIMIT 1");
        self::assertIsString($payload);
        self::assertStringEndsWith('"step":"build_job","outcome":"asked","failure":null,"stop_cause":null,"cause":"question",'.self::NOT_REPORTED.',"context":{"reading":"read","first_turn_tokens":32104,"tool_results":2,"tool_result_bytes":900,"largest":[{"tool":"Bash","shape":"bin\/check","bytes":600},{"tool":"Read","shape":null,"bytes":300}]}}', $payload);
    }

    public function testContextFiguresOutsideTheScriptsFormAreStoredAsMalformedWithoutTheirText(): void
    {
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::CONTEXT, "first_turn 1\nresults 1 9\nlargest 9 Bash PLANT-command\n");

        (void) $this->buildTask()->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' ORDER BY position DESC LIMIT 1");
        self::assertIsString($payload);
        self::assertStringEndsWith(self::NOT_REPORTED.',"context":{"reading":"malformed"}}', $payload);
        self::assertStringNotContainsString('PLANT', $payload);
    }

    public function testAScriptedBuildStoresOnlyContextMetadataInTheLedger(): void
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $usage = static fn (int $input): array => ['input_tokens' => $input, 'output_tokens' => 1, 'cache_read_input_tokens' => 30000, 'cache_creation_input_tokens' => 2000];
        $result = static fn (string $id, string $content): array => ['type' => 'user', 'message' => ['role' => 'user', 'content' => [['tool_use_id' => $id, 'type' => 'tool_result', 'content' => $content, 'is_error' => false]]], 'session_id' => '5e55'];
        $records = [
            ['type' => 'assistant', 'message' => ['id' => 'msg_01', 'type' => 'message', 'content' => [['type' => 'tool_use', 'id' => 'toolu_a', 'name' => 'Bash', 'input' => ['command' => 'bin/check --fast PLANT-raw-command', 'description' => 'PLANT-description']]], 'usage' => $usage(104)], 'session_id' => '5e55'],
            ['type' => 'assistant', 'message' => ['id' => 'msg_02', 'type' => 'message', 'content' => [['type' => 'tool_use', 'id' => 'toolu_b', 'name' => 'Read', 'input' => ['file_path' => '/work/clone/PLANT-path']]], 'usage' => $usage(900)], 'session_id' => '5e55'],
            $result('toolu_b', 'PLANT-result-body '.str_repeat('r', 281)),
            $result('toolu_a', 'PLANT-result-body '.str_repeat('a', 581)),
        ];
        $printed = implode("\n", array_map(static fn (array $record): string => "printf '%s\\n' ".escapeshellarg(json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), $records));

        [, $payload] = $this->buildJobRowOfAWatchedScript($printed."\n".<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            printf 'feat: build the task\n' > PR.md
            exec sleep 120
            SH);

        $row = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($row);
        self::assertSame(
            ['reading' => 'read', 'first_turn_tokens' => 32104, 'tool_results' => 2, 'tool_result_bytes' => 902, 'largest' => [['tool' => 'Bash', 'shape' => 'bin/check', 'bytes' => 601], ['tool' => 'Read', 'shape' => null, 'bytes' => 301]]],
            $row['context'] ?? null,
        );
        self::assertStringNotContainsString('PLANT', $payload);
        self::assertStringNotContainsString('toolu_', $payload);
    }

    public function testABugTaskWithAnEmptyPartIsParkedWithAQuestionNamingIt(): void
    {
        $task = Issues::task(7, ['intakt', 'bug'], ['body' => "## When\nopen the page\n## Today\n\n## Expected\nit loads\n## Must keep working\nthe list"]);

        $outcome = $this->buildTask($task)->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        self::assertTrue($outcome->parked());
        self::assertStringContainsString('missing: Today.', $this->question());
    }

    public function testABugTaskWithAllFourPartsGoesOnToTheBuildJob(): void
    {
        $task = Issues::task(7, ['intakt', 'bug'], ['body' => "**When:** a\n**Today:** b\n**Expected:** c\n**Must keep working:** d"]);

        $outcome = $this->buildTask($task)->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        self::assertTrue($outcome->parked());
        self::assertStringContainsString('PLANT-question', $this->question());
    }

    public function testATaskWithoutTheBugLabelIsNotCheckedForTheFourParts(): void
    {
        $outcome = $this->buildTask(Issues::task(7, ['intakt'], ['body' => 'no parts at all']))->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        self::assertTrue($outcome->parked());
        self::assertStringContainsString('PLANT-question', $this->question());
    }

    #[TestWith([BuildStopCause::NoProgress])]
    #[TestWith([BuildStopCause::RepeatedCommand])]
    #[TestWith([BuildStopCause::RepeatedError])]
    #[TestWith([BuildStopCause::AlternatingActions])]
    #[TestWith([BuildStopCause::RunawayCeiling])]
    #[TestWith([BuildStopCause::PerTaskTotal])]
    public function testAStoppedBuildJobIsStoredWithItsStopCauseInTheBuildJobLedgerRow(BuildStopCause $cause): void
    {
        new Filesystem()->remove([$this->folder.'/output/'.RunBuildJob::QUESTION, $this->folder.'/output/'.RunBuildJob::BUNDLE]);
        $stopped = new BuildJob('alpha', $this->folder.'/clone', 'feat/task', new BuildBrief('x', new Decisions(), null), Tier::Standard, 'intakt-job-alpha:1');
        $scripted = new ScriptedJobRunner($this->folder.'/output');
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($scripted, $stopped, $cause): JobResult {
            $this->stops->record($stopped, $cause);

            return $scripted->run($spec);
        });

        $outcome = $this->buildTask(runner: $runner)->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        self::assertSame([BuildStep::BuildJob, BuildVerdict::NoCommits->reason()], [$outcome->last, $outcome->failure]);
        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' ORDER BY position DESC LIMIT 1");
        self::assertIsString($payload);
        self::assertStringEndsWith('"step":"build_job","outcome":"failed","failure":"'.BuildVerdict::NoCommits->reason().'","stop_cause":"'.$cause->value.'","cause":"'.OutcomeCause::ofStop($cause)->value.'",'.self::NOT_REPORTED.'}', $payload);
    }

    public function testAStoppedBuildJobWhoseEndEventIsNotRecordedIsStoredWithItsStopCauseInTheFailedRow(): void
    {
        $stopped = new BuildJob('alpha', $this->folder.'/clone', 'feat/task', new BuildBrief('x', new Decisions(), null), Tier::Standard, 'intakt-job-alpha:1');
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($stopped): never {
            $this->stops->record($stopped, BuildStopCause::RunawayCeiling);

            throw JobEventNotRecorded::for('job_ended', 'the database is locked');
        });

        $outcome = $this->buildTask(runner: $runner)->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        self::assertSame(BuildStep::BuildJob, $outcome->last);
        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' ORDER BY position DESC LIMIT 1");
        self::assertIsString($payload);
        self::assertStringEndsWith('"step":"build_job","outcome":"failed","failure":"The ledger did not record the job event \"job_ended\": the database is locked","stop_cause":"runaway_ceiling","cause":"ceiling","usage":null}', $payload);
    }

    public function testAStoppedBuildJobThatAsksAQuestionKeepsItsStopCauseInTheBuildJobLedgerRow(): void
    {
        self::assertSame(['build_job', 'asked', 'no_progress'], $this->lastBuildJobRowOfAStoppedJobThatAsks());
    }

    public function testAStoppedBuildJobWhoseParkingIsRefusedKeepsItsStopCauseInTheFailedBuildJobRow(): void
    {
        if (!$this->connection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('The trigger that refuses the parked row is written in SQLite.');
        }

        $this->connection()->executeStatement("CREATE TRIGGER refuse_park BEFORE INSERT ON build_parked_task BEGIN SELECT RAISE(ABORT, 'refused'); END");

        self::assertSame(['build_job', 'failed', 'no_progress'], $this->lastBuildJobRowOfAStoppedJobThatAsks());
    }

    public function testABuildScriptItsWatchStopsForNoProgressPastTheIdleLimitHandsBackItsCommitAndIsStoredWithTheCauseInTheBuildJobLedgerRow(): void
    {
        // The 42 tokens pass the allowance and stay below the ceiling, because only a build over its allowance is stopped for no progress and the stop must be the idle limit's.
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $history = new BuildHistory();
        $runner = new WatchedBuildScriptRunner($history, <<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":40,"output_tokens":2,"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}}'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            printf 'feat: build the task\n' > PR.md
            exec sleep 120
            SH, $this->clock, 300);

        // Refused, because what the hand-back check makes of the bundle is not this test's; the bundle itself is read below.
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new RefusedHandBack(HandBackRefusal::Unreadable));

        try {
            (void) $this->buildTask(
                runner: $runner,
                checks: $checks,
            )->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

            self::assertSame([false, false, true], $runner->looks);
            self::assertStringContainsString("claude stopped by the orchestrator, its commits are kept\n", (string) file_get_contents($history->folder.'/output/build.log'));
            $history->inMirror('fetch', '--quiet', $history->folder.'/output/'.RunBuildJob::BUNDLE, 'refs/heads/task:refs/heads/fetched');
            self::assertSame('built', $history->inMirror('show', 'refs/heads/fetched:built.txt'));
        } finally {
            $history->remove();
        }

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' AND payload LIKE '%\"step\":\"build_job\"%'");
        self::assertIsString($payload);
        self::assertStringContainsString('"step":"build_job","outcome":"passed","failure":null,"stop_cause":"no_progress","cause":"no_progress","usage":{"reading":"read","input_tokens":40,"output_tokens":2,', $payload);
    }

    public function testABuildScriptWhoseGitBreaksAfterAReportOfARunningCommandIsStillStoppedForNoProgress(): void
    {
        // The CLI breaks git only once a report shows its commit's fingerprint with a command running (the first report, taken before the commit, shows the CLI itself running with no fingerprint), so the order is forced: a report kept from then on would show the ended command as running for good, the runner's first look waits for one with that fingerprint and no command running, and the CLI waits far past the looks, because only the watch's stop may end it.
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $history = new BuildHistory();
        $runner = new WatchedBuildScriptRunner($history, <<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":40,"output_tokens":2,"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}}'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            printf 'feat: build the task\n' > PR.md
            sleep 300 &
            check=$!
            until cp "$INTAKT_JOB_OUTPUT/progress" "$TMPDIR/seen" 2> /dev/null && [ -n "$(sed -n 1p "$TMPDIR/seen")" ] && [ "$(sed -n 2p "$TMPDIR/seen")" = running ]; do sleep 0.1; done
            printf '\n[invalid config\n' >> .git/config
            kill "$check"
            exec sleep 600
            SH, $this->clock, 300);
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new RefusedHandBack(HandBackRefusal::Unreadable));

        try {
            (void) $this->buildTask(
                runner: $runner,
                checks: $checks,
            )->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

            self::assertSame([false, false, true], $runner->looks);
            self::assertStringContainsString("claude stopped by the orchestrator, its commits are kept\n", (string) file_get_contents($history->folder.'/output/build.log'));
        } finally {
            $history->remove();
        }

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' AND payload LIKE '%\"step\":\"build_job\"%'");
        self::assertIsString($payload);
        self::assertStringContainsString('"stop_cause":"no_progress"', $payload);
    }

    public function testABundleTheHandBackCheckRefusesIsStoredWithTheFailedChecksCauseInItsLedgerRow(): void
    {
        new Filesystem()->remove($this->folder.'/output/'.RunBuildJob::QUESTION);
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new RefusedHandBack(HandBackRefusal::Unreadable));

        (void) $this->buildTask(checks: $checks)->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' ORDER BY position DESC LIMIT 1");
        self::assertIsString($payload);
        self::assertStringContainsString('"step":"hand_back_check","outcome":"failed","failure":"'.HandBackRefusal::Unreadable->reason().'","stop_cause":null,"cause":"failed_checks"', $payload);
    }

    public function testAPrePushCheckThatConflictsWithMainIsStoredWithTheConflictCauseInItsLedgerRow(): void
    {
        new Filesystem()->remove($this->folder.'/output/'.RunBuildJob::QUESTION);
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, str_repeat('a', 40), 0));
        $jobs = self::createStub(CheckJobs::class);
        $jobs->method('run')->willReturn(new CheckJobOutcome(CheckVerdict::ConflictsWithMain));
        $this->checkJobs = $jobs;

        (void) $this->buildTask(checks: $checks)->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' ORDER BY position DESC LIMIT 1");
        self::assertIsString($payload);
        self::assertStringContainsString('"step":"pre_push_check","outcome":"failed","failure":"'.CheckVerdict::ConflictsWithMain->reason().'","stop_cause":null,"cause":"conflict"', $payload);
    }

    public function testABuildScriptWithoutAUsageLogIsStoppedAtTheRunawayCeilingOnTheClockHandsBackItsCommitAndIsStoredWithTheCause(): void
    {
        // No usage at all, so the build stays under its allowance and only the clock can stop it.
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$looks, $payload] = $this->buildJobRowOfAWatchedScript(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            printf 'feat: build the task\n' > PR.md
            exec sleep 120
            SH);

        self::assertSame([false, false, false, true], $looks);
        self::assertStringContainsString('"step":"build_job","outcome":"passed","failure":null,"stop_cause":"runaway_ceiling","cause":"ceiling"', $payload);
    }

    public function testABuildScriptWhoseRunningOutputIsRefusedAtEveryLookIsStillStoppedAtTheRunawayCeilingAndStoredWithTheCause(): void
    {
        // The link stands in the place of question.json before the commit, so every look after the commit is refused; build.sh removes that name at the end, so the output handed back is read and its stop line confirms the stop.
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);

        [$looks, $payload, $refused] = $this->buildJobRowOfAWatchedScript(<<<'SH'
            ln -s / "$INTAKT_JOB_OUTPUT/question.json"
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            printf 'feat: build the task\n' > PR.md
            exec sleep 120
            SH);

        self::assertSame([[false, false, false, true], 4], [$looks, $refused]);
        self::assertStringContainsString('"step":"build_job","outcome":"passed","failure":null,"stop_cause":"runaway_ceiling"', $payload);
    }

    public function testABuildScriptWhoseEarlierJobsInTheLedgerAndItsOwnTimeReachTheTaskTotalIsStoppedWhateverItsUsageSays(): void
    {
        // Two earlier runs whose clone passed and that have no build_job row count as two full sessions, so 2000 seconds of this one reach the total of 8000.
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 8000);
        foreach (['earlier-1', 'earlier-2'] as $id) {
            self::assertTrue($this->ledger()->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, new BuildRun('alpha', 7, $id)->stepPayload(EndedStep::of(BuildStep::Clone, null))))->succeeded());
        }

        [$looks, $payload] = $this->buildJobRowOfAWatchedScript(<<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"output_tokens":0,"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}}'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            printf 'feat: build the task\n' > PR.md
            exec sleep 120
            SH);

        self::assertSame([false, true], $looks);
        self::assertStringContainsString('"step":"build_job","outcome":"passed","failure":null,"stop_cause":"per_task_total","cause":"ceiling","usage":{"reading":"read","input_tokens":1,', $payload);
    }

    public function testABuildScriptThatRepeatsACommandWithTheSameResultIsStoppedAtItsFirstLookAndStoredWithTheCause(): void
    {
        [$looks, $payload] = $this->buildJobRowOfAStuckScript(array_fill(0, 4, ['bin/check --fast', 'FAILURES! Tests: 3, Failures: 1.', false]));

        self::assertSame([true], $looks);
        self::assertStringContainsString('"step":"build_job","outcome":"passed","failure":null,"stop_cause":"repeated_command","cause":"no_progress"', $payload);
    }

    public function testABuildScriptThatRepeatsAnErrorIsStoppedAtItsFirstLookAndStoredWithTheCause(): void
    {
        [$looks, $payload] = $this->buildJobRowOfAStuckScript([
            ['composer instal', 'Command "instal" is not defined.', true],
            ['composer instal --no-scripts', 'Command "instal" is not defined.', true],
            ['composer instal --quiet', 'Command "instal" is not defined.', true],
        ]);

        self::assertSame([true], $looks);
        self::assertStringContainsString('"step":"build_job","outcome":"passed","failure":null,"stop_cause":"repeated_error","cause":"no_progress"', $payload);
    }

    public function testABuildScriptThatAlternatesTwoActionsIsStoppedAtItsFirstLookAndStoredWithTheCause(): void
    {
        $stash = ['git stash', 'Saved working directory', false];
        $pop = ['git stash pop', 'Dropped refs/stash@{0}', false];
        [$looks, $payload] = $this->buildJobRowOfAStuckScript([$stash, $pop, $stash, $pop, $stash, $pop]);

        self::assertSame([true], $looks);
        self::assertStringContainsString('"step":"build_job","outcome":"passed","failure":null,"stop_cause":"alternating_actions","cause":"no_progress"', $payload);
    }

    public function testABuildScriptThatRunsDifferentCommandsIsNotStoppedBeforeItsIdleTime(): void
    {
        [$looks, $payload] = $this->buildJobRowOfAStuckScript([
            ['bin/check --fast', 'FAILURES! Tests: 3, Failures: 1.', false],
            ['vendor/bin/phpunit tests/OneTest.php', 'OK (1 test)', false],
            ['bin/check --fast', 'FAILURES! Tests: 3, Failures: 1.', false],
            ['git commit -m fix', '[task 1a2b3c] fix', false],
        ]);

        // The first look shows the commit, so the idle limit of 600 seconds counts from it and is reached at the 21st look.
        self::assertSame([...array_fill(0, 20, false), true], $looks);
        self::assertStringContainsString('"stop_cause":"no_progress","cause":"no_progress"', $payload);
    }

    protected function setUp(): void
    {
        $this->stops = new RecordedBuildStops();
        $this->clock = new MockClock('2026-11-28 10:00:00 UTC');
        $this->limits = new BuildLimits(1, 1, 1, 1, 3000);
        $this->checkJobs = self::createStub(CheckJobs::class);
        $this->folder = sys_get_temp_dir().'/intakt-build-task-parks-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder.'/clone');
        // A bundle and a text beside the question, because a question ends the build whatever else the job left.
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::BUNDLE, 'BUNDLE');
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::PULL_REQUEST_TEXT, "feat: task 7\n");
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::QUESTION, self::QUESTION);
        $tool = new SchemaTool($this->manager());
        $tool->dropDatabase();
        $tool->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        parent::tearDown();
    }

    /**
     * @return list<mixed>
     */
    private function lastBuildJobRowOfAStoppedJobThatAsks(): array
    {
        $stopped = new BuildJob('alpha', $this->folder.'/clone', 'feat/task', new BuildBrief('x', new Decisions(), null), Tier::Standard, 'intakt-job-alpha:1');
        $scripted = new ScriptedJobRunner($this->folder.'/output');
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($scripted, $stopped): JobResult {
            $this->stops->record($stopped, BuildStopCause::NoProgress);

            return $scripted->run($spec);
        });

        (void) $this->buildTask(runner: $runner)->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' ORDER BY position DESC LIMIT 1");
        self::assertIsString($payload);
        $row = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($row);

        return [$row['step'], $row['outcome'], $row['stop_cause']];
    }

    // Each look moves the clock on by 1000 seconds; the stopped session's commit must come back in the bundle, and the build_job row is read from the SQLite ledger.
    /**
     * @return array{list<bool>, string, int}
     */
    private function buildJobRowOfAWatchedScript(string $cli): array
    {
        $history = new BuildHistory();
        $runner = new WatchedBuildScriptRunner($history, $cli, $this->clock, 1000);
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new RefusedHandBack(HandBackRefusal::Unreadable));

        try {
            (void) $this->buildTask(
                runner: $runner,
                checks: $checks,
            )->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

            self::assertStringContainsString("claude stopped by the orchestrator, its commits are kept\n", (string) file_get_contents($history->folder.'/output/build.log'));
            $history->inMirror('fetch', '--quiet', $history->folder.'/output/'.RunBuildJob::BUNDLE, 'refs/heads/task:refs/heads/fetched');
            self::assertSame('built', $history->inMirror('show', 'refs/heads/fetched:built.txt'));
        } finally {
            $history->remove();
        }

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' AND payload LIKE '%\"step\":\"build_job\"%'");
        self::assertIsString($payload);

        return [$runner->looks, $payload, $runner->refusedLooks];
    }

    // The CLI writes its tool steps as valid stream JSON, as the CLI's stream does, each message with its own ids and usage, and commits only once the progress report holds all of them, so the first look already sees them; each look moves the clock on by 30 seconds, far inside the idle limit of 600, and the 10 tokens of each message pass the allowance.
    /**
     * @param list<array{string, string, bool}> $steps
     *
     * @return array{list<bool>, string}
     */
    private function buildJobRowOfAStuckScript(array $steps): array
    {
        $this->limits = new BuildLimits(10, 600, 1000, 10000, 9000);
        $records = '';
        foreach ($steps as $at => [$command, $result, $failed]) {
            $call = ['type' => 'assistant', 'message' => ['id' => 'msg_0'.$at, 'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'toolu_0'.$at, 'name' => 'Bash', 'input' => ['command' => $command, 'description' => 'Attempt '.$at]]], 'usage' => ['input_tokens' => 9, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0]], 'session_id' => '5e55', 'uuid' => 'a'.$at];
            $answer = ['type' => 'user', 'message' => ['role' => 'user', 'content' => [['tool_use_id' => 'toolu_0'.$at, 'type' => 'tool_result', 'content' => $result, 'is_error' => $failed]]], 'session_id' => '5e55', 'uuid' => 'b'.$at];
            $records .= sprintf("printf '%%s\\n' %s %s\n", escapeshellarg(json_encode($call, JSON_THROW_ON_ERROR)), escapeshellarg(json_encode($answer, JSON_THROW_ON_ERROR)));
        }
        $lines = 1 + 2 * count($steps);
        $history = new BuildHistory();
        $runner = new WatchedBuildScriptRunner($history, <<<SH
            {$records}
            until [ "\$(grep -c . "\$INTAKT_JOB_OUTPUT/progress" 2> /dev/null)" = {$lines} ]; do sleep 0.1; done
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            printf 'feat: build the task\\n' > PR.md
            exec sleep 120
            SH, $this->clock, 30);
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new RefusedHandBack(HandBackRefusal::Unreadable));

        try {
            (void) $this->buildTask(
                runner: $runner,
                checks: $checks,
            )->run(new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', $this->folder.'/clone', 'intakt-job-alpha:1'));

            self::assertStringContainsString("claude stopped by the orchestrator, its commits are kept\n", (string) file_get_contents($history->folder.'/output/build.log'));
            $history->inMirror('fetch', '--quiet', $history->folder.'/output/'.RunBuildJob::BUNDLE, 'refs/heads/task:refs/heads/fetched');
            self::assertSame('built', $history->inMirror('show', 'refs/heads/fetched:built.txt'));
        } finally {
            $history->remove();
        }

        $payload = $this->connection()->fetchOne("SELECT payload FROM ledger_event WHERE kind = 'build_step_ended' AND payload LIKE '%\"step\":\"build_job\"%'");
        self::assertIsString($payload);

        return [$runner->looks, $payload];
    }

    private function buildTask(?ListedIssue $task = null, ?JobRunner $runner = null, ?HandBackChecks $checks = null): BuildTask
    {
        $reads = self::createStub(IssueReads::class);
        $reads->method('readOpen')->willReturn($task ?? Issues::task(7));
        $checkout = self::createStub(BuildCheckout::class);
        $routing = self::createStub(BuildRouting::class);
        $routing->method('tierFor')->willReturn(new TierChoice(Tier::Standard, TierReason::Default));
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('resolve')->willReturn(new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'));
        $builds = new RunBuildJob($tiers, new DeveloperPrompt(new Fence(), new PromptCut(new Fence())), $runner ?? new ScriptedJobRunner($this->folder.'/output'), new PhpGate(), new GatesAtOnce(12, 1), 1500, new Filesystem(), self::SCRIPT, self::PRECHECK, $this->folder.'/prompts', $this->stops, $this->limits, new IsolatedSessionLog(__DIR__.'/../../../../../vendor/autoload.php'), new BuildJobObserver($this->clock, new BundleTrees(new HardenedGit(), new Filesystem(), new ChangedFiles(), new StrippedBlobs(), new GitStream())), new BuildStopRule($this->clock));
        $files = new HandBackFile($checkout, new Filesystem(), $this->folder.'/hand-backs');
        $parked = self::getContainer()->get(ParkedTasks::class);
        self::assertInstanceOf(ParkedTasks::class, $parked);
        $umbrellas = self::createStub(SplitUmbrellas::class);
        $umbrellas->method('of')->willReturn(new UmbrellaTasks());

        return new BuildTask(new TaskAdmission($reads, $umbrellas, new OpenPullRequestOfTask($this->ledger(), self::createStub(OpenChanges::class))), $checkout, $routing, $builds, new HandBackCheck($checkout, $checks ?? self::createStub(HandBackChecks::class), $files, new BuildChangeSize(new HardenedGit(), __DIR__.'/../../Fixtures/size-within-target.sh')), new PrePushCheck($this->checkJobs, $files, new NoRegressionTests(), new NullLogger()), new PullRequestTextCheck($checkout, self::createStub(PullRequestTextRound::class)), new PushStep(self::createStub(BranchPush::class), $checkout), $parked, new PullRequestStep(self::createStub(BranchPush::class), $checkout), $this->ledger(), new PushRemoteCheck(self::createStub(ConfiguredRepositories::class)), new LockFactory(new InMemoryStore()), new EarlierBuildJobs($this->ledger()), new FileBuildRemainder(self::createStub(TaskParts::class)), new BuildLogin(new OneLogin(), AutomatedBuilds::WithADummyLogin), new WeeklyShareOfBuild(self::createStub(WeeklyUseMeter::class), self::createStub(WeeklyBuildShares::class), self::createStub(ManagerRegistry::class), new NullLogger()));
    }

    private function question(): string
    {
        $question = $this->connection()->fetchOne('SELECT question FROM build_parked_task');
        self::assertIsString($question);

        return $question;
    }

    private function ledger(): Ledger
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);

        return $ledger;
    }

    private function connection(): Connection
    {
        return $this->manager()->getConnection();
    }

    private function manager(): EntityManagerInterface
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $manager = $registry->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
