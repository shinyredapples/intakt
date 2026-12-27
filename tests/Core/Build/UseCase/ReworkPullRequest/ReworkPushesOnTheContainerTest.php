<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Contract\ReworkHolds;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\ReworkPullRequest\HeldHeads;
use Intakt\Core\Build\UseCase\ReworkPullRequest\MainHead;
use Intakt\Core\Build\UseCase\ReworkPullRequest\RedHeadBehindMain;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkPullRequestCommand;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\SizePushedHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\ProjectSizeLimit;
use Intakt\Core\Review\Contract\ReviewSizeLimit;
use Intakt\Core\Review\Contract\ReviewSizeLimits;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Build\LocalOpenChanges;
use Intakt\Tests\Core\Build\ReadingDuringJobRunner;
use Intakt\Tests\Core\Build\RecordedMainBranch;
use Intakt\Tests\Core\Build\ScriptedJobRunner;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Plugin\GitHubForge\RecordedOwnerDecisions;
use Intakt\Tests\Support\CompiledContainers;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\SecondProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\Process;
use Throwable;

// The whole command on the container with SQLite, the scripted runner and a local git remote, so the real wiring takes a sent-back head to a new head; key and mirrors are the test's own, so nothing goes under var.
#[Group('persistence')]
#[CoversClass(ReworkPullRequestCommand::class)]
#[CoversClass(BuildTask::class)]
#[CoversClass(HeldHeads::class)]
#[CoversClass(HoldReason::class)]
#[CoversClass(RedHeadBehindMain::class)]
#[UsesClass(MainHead::class)]
#[UsesClass(LocalOpenChanges::class)]
#[UsesClass(RecordedMainBranch::class)]
#[UsesClass(ScriptedJobRunner::class)]
#[UsesClass(PullRequestHead::class)]
#[UsesClass(SizePushedHead::class)]
final class ReworkPushesOnTheContainerTest extends KernelTestCase
{
    private const string CHANGE = 'https://github.com/acme/widgets/pull/10';
    private const string NEEDS_OUTSIDE = "feat(widgets): add the thing\n\nNeeds outside change: a release of the tool the builds run on\n";
    private const string ALREADY_RUNNING = "rework refused (already_running): a rework run of the head of pull request 10 is still going, so no second one starts\n";
    private const string BUILDING = 'building';
    private const string BUILD_ON = 'build on';

    // A minute, because the steps before the build job, or a whole second request, can outlast the default wait on a busy machine.
    private const float SECONDS_TO_BUILD = 60.0;
    private const array IDENTITY = ['-c', 'user.name=Builder', '-c', 'user.email=builder@example.com'];

    // The build's tier on Claude Code, because a build job runs only there; no `github` entry, so the local remote is the project's remote.
    private const string PROJECTS = "projects:\n    acme:\n        tiers:\n            strong: { provider: claude_code, model: claude-opus-5-5 }\n            standard: { provider: claude_code, model: claude-sonnet-5-5 }\n            light: { provider: claude_code, model: claude-haiku-5-5 }\n        build: { tier: standard }\n";

    /** @var array<string, array{mixed, mixed}> */
    private array $saved = [];

    private CompiledContainers $containers;

    private string $folder;

    private TemporaryRepository $remote;

    private string $sentBack;

    private string $main;

    public function testASentBackHeadGetsANewSignedHeadOnTheSameBranchAndNoSecondPullRequest(): void
    {
        $tester = $this->rework();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringStartsWith("rework accepted: run 1 of 3\n", $tester->getDisplay());
        self::assertStringEndsWith("pre_push_check passed\npush passed\nrework pushed: the new head is on feat/10, the branch of pull request 10\n", $tester->getDisplay());
        self::assertSame($this->sentBack, $this->onTheRemote('rev-parse', 'feat/10^'));
        self::assertStringContainsString("\ngpgsig ", $this->onTheRemote('cat-file', 'commit', 'feat/10'));
        self::assertSame([self::CHANGE], array_map(static fn (RecordedEvent $recorded): ?string => PayloadFields::of($recorded)->text('change'), [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)]));
    }

    public function testAGreenHeadTheOwnerSentBackOnGitHubGetsANewHeadOnTheSameBranch(): void
    {
        $this->listAsOpenWithCi($this->sentBack, 'succeeded');
        $pull = new RecordedOwnerDecisions('acme/widgets', 10, $this->sentBack, 'acme');
        $pull->commented(RecordedOwnerDecisions::OWNER, 'changes '.$this->sentBack.' Rename the option.', '2026-11-25T09:00:00Z');
        $redactor = self::getContainer()->get(Redactor::class);
        self::assertInstanceOf(Redactor::class, $redactor);
        $pull->recordIn($this->ledger(), $redactor);

        $tester = $this->rework(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertMatchesRegularExpression('/<<<UNTRUSTED owner note (fence-[0-9a-f]{16})>>>\nRename the option\.\n<<<END \1>>>/', $tester->getDisplay());
        self::assertStringEndsWith("rework pushed: the new head is on feat/10, the branch of pull request 10\n", $tester->getDisplay());
        self::assertSame($this->sentBack, $this->onTheRemote('rev-parse', 'feat/10^'));
    }

    public function testTheReworkRecordsItsStepsEndingAtThePushOfTheNewHead(): void
    {
        $this->rework();

        $rows = array_values(array_filter(array_map(PayloadFields::of(...), [...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]), static fn (PayloadFields $fields): bool => 'run-1' !== $fields->text('run')));
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push'], array_map(static fn (PayloadFields $fields): ?string => $fields->text('step'), $rows));
        self::assertSame(['feat/10', $this->onTheRemote('rev-parse', 'feat/10'), null], [$rows[6]->text('branch'), $rows[6]->text('head'), $rows[6]->text('next')]);
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)]);
    }

    public function testAReworkQuestionNamesThePullRequestAndHeadUntilALaterReworkBuilds(): void
    {
        $files = new Filesystem();
        $files->rename($this->folder.'/output/'.RunBuildJob::BUNDLE, $this->folder.'/'.RunBuildJob::BUNDLE);
        $files->dumpFile($this->folder.'/output/'.RunBuildJob::QUESTION, '{"question":"Keep the old flag?","choices":["keep it","drop it"],"recommendation":"drop it"}');

        $asked = $this->rework('first-clone');
        $parked = $this->parkedQuestions()->of('acme', 42)?->pullRequestHead;
        $files->remove($this->folder.'/output/'.RunBuildJob::QUESTION);
        $files->rename($this->folder.'/'.RunBuildJob::BUNDLE, $this->folder.'/output/'.RunBuildJob::BUNDLE);
        $built = $this->rework('second-clone');

        self::assertStringEndsWith("build_job asked: the task is parked until its question is answered\n", $asked->getDisplay());
        self::assertEquals(new PullRequestHead(new ChangeId(self::CHANGE), new CommitId($this->sentBack)), $parked);
        self::assertSame(Command::SUCCESS, $built->getStatusCode(), $built->getDisplay());
        self::assertNull($this->parkedQuestions()->of('acme', 42));
    }

    public function testAnUnchangedReworkThatNeedsAnOutsideChangeHoldsTheHeadWithoutAPush(): void
    {
        $this->leaveTheHeadUnchanged(self::NEEDS_OUTSIDE);

        $tester = $this->rework();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringEndsWith("build_job failed: the build made no commit on the task's branch\nrework held (red_ci): the head of pull request 10 waits for a change outside it until main moves, which releases it into a rework that merges main first\n", $tester->getDisplay());
        self::assertSame($this->sentBack, $this->onTheRemote('rev-parse', 'feat/10'));
        self::assertCount(0, [...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)]);
        $held = PayloadFields::of($this->only(LedgerEventKind::ReworkHeld));
        self::assertSame(['acme', self::CHANGE, $this->sentBack, $this->main, 'red_ci'], [$held->text('project'), $held->text('change'), $held->text('head'), $held->text('main'), $held->text('reason')]);
        self::assertSame('red_ci', $held->text('reason'), 'The sent-back head has red CI.');
    }

    public function testAHeldHeadIsRefusedWithoutUsingUpARun(): void
    {
        $this->leaveTheHeadUnchanged(self::NEEDS_OUTSIDE);
        $this->rework('first-clone');

        $again = $this->rework('second-clone');

        self::assertSame(Command::FAILURE, $again->getStatusCode());
        self::assertSame("rework refused (held): the head of pull request 10 is on hold, because its last rework left it unchanged waiting for a change outside it; a move of main releases it\n", $again->getDisplay());
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::ReworkAccepted)]);
    }

    public function testAMoveOfMainReleasesTheHoldOnceIntoAReworkThatMergesMainFirst(): void
    {
        $this->leaveTheHeadUnchanged(self::NEEDS_OUTSIDE);
        $this->rework('first-clone');
        $this->holds()->releaseWhereMainMoved('acme');
        $unmoved = [...$this->ledger()->readOfKind(LedgerEventKind::ReworkHoldReleased)];
        $moved = $this->moveMain();

        $this->holds()->releaseWhereMainMoved('acme');
        $this->holds()->releaseWhereMainMoved('acme');
        $released = $this->rework('second-clone', OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame([], $unmoved);
        $release = PayloadFields::of($this->only(LedgerEventKind::ReworkHoldReleased));
        // Two holds, because the released rework again made no commit and named the outside change: a fruitless release counts a run and holds again.
        $holds = [...$this->ledger()->readOfKind(LedgerEventKind::ReworkHeld)];
        self::assertCount(2, $holds);
        self::assertSame([$holds[0]->id->toRfc4122(), $moved, 'merge_main'], [$release->text('hold'), $release->text('main'), $release->text('route')]);
        self::assertStringStartsWith("rework accepted: run 2 of 3\n", $released->getDisplay());
        self::assertStringContainsString(DeveloperPrompt::MERGE_MAIN, $released->getDisplay());
    }

    public function testOnlyTheFirstRunAfterAReleaseMergesMainSoAFailedOneLeavesTheNextAnOrdinaryRework(): void
    {
        $this->leaveTheHeadUnchanged(self::NEEDS_OUTSIDE);
        $this->rework('first-clone');
        $this->moveMain();
        $this->holds()->releaseWhereMainMoved('acme');
        $this->leaveTheHeadUnchanged("feat(widgets): add the thing\n\nNothing to change here.\n");

        $released = $this->rework('second-clone', OutputInterface::VERBOSITY_VERBOSE);
        $next = $this->rework('third-clone', OutputInterface::VERBOSITY_VERBOSE);

        self::assertStringContainsString(DeveloperPrompt::MERGE_MAIN, $released->getDisplay());
        self::assertStringEndsWith("build_job failed: the build made no commit on the task's branch\n", $released->getDisplay());
        self::assertStringStartsWith("rework accepted: run 3 of 3\n", $next->getDisplay());
        self::assertStringNotContainsString(DeveloperPrompt::MERGE_MAIN, $next->getDisplay());
        $accepted = array_map(static fn (RecordedEvent $row): ?string => PayloadFields::of($row)->text('release'), [...$this->ledger()->readOfKind(LedgerEventKind::ReworkAccepted)]);
        self::assertSame([null, $this->only(LedgerEventKind::ReworkHoldReleased)->id->toRfc4122(), null], $accepted);
    }

    public function testAReleasedReworkMayHandBackAMergeOfMainAndPushesIt(): void
    {
        $this->leaveTheHeadUnchanged(self::NEEDS_OUTSIDE);
        $this->rework('first-clone');
        $this->bundleAMergeOfTheMovedMain();
        $this->holds()->releaseWhereMainMoved('acme');

        $released = $this->rework('second-clone');

        self::assertSame(Command::SUCCESS, $released->getStatusCode(), $released->getDisplay());
        self::assertStringEndsWith("rework pushed: the new head is on feat/10, the branch of pull request 10\n", $released->getDisplay());
        self::assertSame(1, (int) $this->onTheRemote('rev-list', '--count', '--merges', 'feat/10', '^'.$this->sentBack));
    }

    public function testAnOrdinaryReworkRefusesTheMergeOfMainTheSameBundleCarries(): void
    {
        $this->bundleAMergeOfTheMovedMain();

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringNotContainsString('rework pushed', $tester->getDisplay());
        self::assertStringContainsString('hand_back_check failed', $tester->getDisplay());
        self::assertSame($this->sentBack, $this->onTheRemote('rev-parse', 'feat/10'));
    }

    public function testARedHeadBehindMainWhoseOwnCheckPassedIsReworkedWithAMergeOfMainAndPushed(): void
    {
        $this->pushedAfterAPassedCheck();
        $this->bundleAMergeOfTheMovedMain();

        $tester = $this->rework(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringStartsWith("rework accepted: run 1 of 3\n", $tester->getDisplay());
        self::assertStringContainsString(DeveloperPrompt::MERGE_MAIN_FOR_RED_CI, $tester->getDisplay());
        self::assertStringEndsWith("rework pushed: the new head is on feat/10, the branch of pull request 10\n", $tester->getDisplay());
        self::assertSame(['1', '0'], [$this->onTheRemote('rev-list', '--count', '--merges', 'feat/10', '^'.$this->sentBack), $this->onTheRemote('rev-list', '--count', 'main', '^feat/10')]);
    }

    public function testAMainThatMovesAfterTheForgeNamedItIsMergedFirstThoughTheHeadHoldsTheNamedCommit(): void
    {
        $this->pushedAfterAPassedCheck();
        $this->bundleAMergeOfTheMovedMain();
        new Filesystem()->dumpFile($this->folder.'/main', $this->main);

        $tester = $this->rework(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString(DeveloperPrompt::MERGE_MAIN_FOR_RED_CI, $tester->getDisplay());
        self::assertSame('0', $this->onTheRemote('rev-list', '--count', 'main', '^feat/10'));
    }

    public function testARedHeadThatHoldsCurrentMainGetsAnOrdinaryRework(): void
    {
        $this->pushedAfterAPassedCheck();

        $tester = $this->rework(verbosity: OutputInterface::VERBOSITY_VERBOSE);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringNotContainsString(DeveloperPrompt::MERGE_MAIN_FOR_RED_CI, $tester->getDisplay());
    }

    public function testAReleasedHoldIsStillSpentWhenItsRedHeadIsAlsoBehindMain(): void
    {
        $this->pushedAfterAPassedCheck();
        $this->leaveTheHeadUnchanged(self::NEEDS_OUTSIDE);
        $this->rework('first-clone');
        $this->moveMain();
        $this->holds()->releaseWhereMainMoved('acme');

        $released = $this->rework('second-clone', OutputInterface::VERBOSITY_VERBOSE);

        self::assertStringContainsString(DeveloperPrompt::MERGE_MAIN_FOR_RED_CI, $released->getDisplay());
        self::assertStringNotContainsString(DeveloperPrompt::MERGE_MAIN, $released->getDisplay());
        $accepted = array_map(static fn (RecordedEvent $row): ?string => PayloadFields::of($row)->text('release'), [...$this->ledger()->readOfKind(LedgerEventKind::ReworkAccepted)]);
        self::assertSame([null, $this->only(LedgerEventKind::ReworkHoldReleased)->id->toRfc4122()], $accepted);
    }

    public function testAnUnchangedReworkThatNamesNoOutsideChangeStillFailsAndHoldsNothing(): void
    {
        $this->leaveTheHeadUnchanged("feat(widgets): add the thing\n\nNothing to change here.\n");

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringEndsWith("build_job failed: the build made no commit on the task's branch\n", $tester->getDisplay());
        self::assertSame([], [...$this->ledger()->readOfKind(LedgerEventKind::ReworkHeld)]);
    }

    public function testAnUnchangedReworkWhoseMainCannotBeReadIsNotHeld(): void
    {
        $this->leaveTheHeadUnchanged(self::NEEDS_OUTSIDE);
        new Filesystem()->remove($this->folder.'/main');

        $tester = $this->rework();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringEndsWith("rework not held: main of project \"acme\" could not be read, so a move of it could not release the hold\n", $tester->getDisplay());
        self::assertSame([], [...$this->ledger()->readOfKind(LedgerEventKind::ReworkHeld)]);
    }

    // Measured by the production sizing from the remote's own commits, so the head the first rework pushed is what outgrows the limit.
    public function testAHeadAReworkPushedPastTheSplitTierIsHandedOverWithoutAnotherBuildOrAHold(): void
    {
        $first = $this->rework('first-clone');
        $pushed = $this->onTheRemote('rev-parse', 'feat/10');
        $this->listAsOpenWithCi($pushed, 'failed');
        $steps = count([...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]);

        $again = $this->rework('second-clone');

        self::assertSame([Command::SUCCESS, Command::FAILURE], [$first->getStatusCode(), $again->getStatusCode()], $first->getDisplay());
        self::assertStringStartsWith("rework refused (past_split_tier): the head of pull request 10 is past the review size limit, so no run starts and the Maintainer splits the task\n", $again->getDisplay());
        self::assertSame('split_tier', PayloadFields::of($this->only(LedgerEventKind::TaskHandedOver))->text('cause'));
        self::assertSame($pushed, PayloadFields::of($this->only(LedgerEventKind::HeadSplitRequested))->text('head'));
        self::assertSame($this->sentBack, PayloadFields::of($this->only(LedgerEventKind::ReworkAccepted))->text('head'));
        self::assertSame([$steps, 0, $pushed], [count([...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]), count([...$this->ledger()->readOfKind(LedgerEventKind::ReworkHeld)]), $this->onTheRemote('rev-parse', 'feat/10')]);
    }

    public function testASecondRequestWhileTheFirstBuildsIsRefusedSoOneRunIsCountedAndOneBuildStarts(): void
    {
        $first = $this->reworkInAnotherProcess();

        try {
            $first->waitFor(self::BUILDING, self::SECONDS_TO_BUILD);
            $second = $this->rework('second-clone');
            $first->mark(self::BUILD_ON);
            $first->waitForItsEndAtMost(self::SECONDS_TO_BUILD);
        } catch (Throwable $failure) {
            $first->abandon();

            throw $failure;
        }

        self::assertSame([Command::FAILURE, self::ALREADY_RUNNING], [$second->getStatusCode(), $second->getDisplay()]);
        $built = $first->outcome();
        self::assertStringStartsWith("rework accepted: run 1 of 3\n", $built);
        self::assertStringEndsWith("rework pushed: the new head is on feat/10, the branch of pull request 10\n", $built);
        self::assertSame('1', PayloadFields::of($this->only(LedgerEventKind::ReworkAccepted))->text('run'));
        self::assertSame('already_running', PayloadFields::of($this->only(LedgerEventKind::ReworkRefused))->text('reason'));
        self::assertSame(1, $this->startedBuilds());
    }

    // A command the first run started still lives when the retry comes, because a git command can outlive its killed run and must not keep the head taken.
    public function testAfterThatProcessIsKilledTheNextRequestIsAcceptedThoughACommandItStartedStillRuns(): void
    {
        $first = $this->reworkInAnotherProcess();

        try {
            $first->waitFor(self::BUILDING, self::SECONDS_TO_BUILD);
            $refused = $this->rework('second-clone');
        } finally {
            $first->abandon();
        }

        $command = $this->pidIn($this->folder.'/command.pid');

        try {
            $commandAlive = posix_kill($command, 0);
            $retried = $this->rework('third-clone');
        } finally {
            posix_kill($command, SIGKILL);
        }

        self::assertSame(self::ALREADY_RUNNING, $refused->getDisplay());
        self::assertTrue($commandAlive);
        self::assertSame(Command::SUCCESS, $retried->getStatusCode(), $retried->getDisplay());
        self::assertStringStartsWith("rework accepted: run 2 of 3\n", $retried->getDisplay());
        self::assertSame(2, $this->startedBuilds());
    }

    public static function tearDownAfterClass(): void
    {
        self::compiledContainers()->remove();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-rework-push-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir([$this->folder.'/output', $this->folder.'/keys']);
        new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'orchestrator', '-f', $this->folder.'/keys/signing_key'])->mustRun();
        $this->remote = new TemporaryRepository();
        $this->remote->commitFile('a.txt', 'one');
        $this->remote->checkoutNewBranch('feat/10');
        $this->sentBack = $this->remote->commitSignedWith($this->folder.'/keys/signing_key', 'Build task 42');
        $this->remote->checkout('main');
        $this->main = $this->onTheRemote('rev-parse', 'main');
        $files->dumpFile($this->folder.'/main', $this->main);
        $this->scriptTheJobs();
        $files->dumpFile($this->folder.'/ci-runs.json', json_encode([$this->sentBack => [['name' => 'ci', 'change' => self::CHANGE, 'state' => 'failed', 'created_at' => '2026-12-01T10:00:00+00:00']]], JSON_THROW_ON_ERROR));

        $files->dumpFile($this->folder.'/intakt.yaml', self::PROJECTS);

        $this->setVariables(['REWORK_RECORDING' => $this->folder.'/ci-runs.json', 'REWORK_THREAD' => dirname(__DIR__, 2).'/Fixtures/rework-thread.json', 'BUILD_RECORDING' => dirname(__DIR__, 2).'/Fixtures/rework-issues.json', 'BUILD_JOB_OUTPUT' => $this->folder.'/output', 'REWORK_MAIN' => $this->folder.'/main', 'CLAUDE_CODE_OAUTH_TOKEN' => 'placeholder', 'INTAKT_CONFIG' => $this->folder.'/intakt.yaml']);
        self::ensureKernelShutdown();
        $this->containers = self::compiledContainers();
        // Keyed by the project file's text alone, because its path changes per test and the container is built from the text.
        $this->containers->useFor([self::PROJECTS]);
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        self::getContainer()->set(SigningKey::class, new SigningKey($this->folder.'/keys/signing_key', new Filesystem(), new GuardedRun()));
        self::getContainer()->set(Mirrors::class, new Mirrors($this->folder.'/mirrors'));
        self::getContainer()->set(PushedHeadSizing::class, $this->sizingOfTheRemote());
        self::getContainer()->set(RedHeadBehindMain::class, new RedHeadBehindMain($this->ledger(), new MainHead([new RecordedMainBranch($this->folder.'/main')]), $this->queries(), $this->watched()));
        $this->opened();
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$server, $env]) {
            unset($_SERVER[$name], $_ENV[$name]);

            if (null !== $server) {
                $_SERVER[$name] = $server;
            }

            if (null !== $env) {
                $_ENV[$name] = $env;
            }
        }

        new Filesystem()->remove($this->folder);
        $this->remote->remove();
        parent::tearDown();
        $this->containers->restoreTheSharedCache();
    }

    private static function compiledContainers(): CompiledContainers
    {
        return CompiledContainers::beside(self::createKernel()->getCacheDir(), 'rework-push');
    }

    // A commit on the sent-back head, bundled as docker/job/build.sh does, and a passed check, because the scripted runner serves one folder to both jobs.
    private function scriptTheJobs(): void
    {
        $job = $this->folder.'/job';
        new Process(['git', 'clone', '--quiet', '--branch', 'feat/10', $this->remote->path, $job])->mustRun();
        $files = new Filesystem();
        $files->dumpFile($job.'/b.txt', 'two');
        new Process(['git', 'add', 'b.txt'], $job)->mustRun();
        new Process(['git', ...self::IDENTITY, 'commit', '--quiet', '-m', 'Rework task 42'], $job)->mustRun();
        new Process(['git', 'bundle', 'create', '--quiet', $this->folder.'/output/'.RunBuildJob::BUNDLE, 'feat/10', '^origin/main'], $job)->mustRun();
        $files->dumpFile($this->folder.'/output/'.RunBuildJob::PULL_REQUEST_TEXT, "feat(widgets): add the thing\n\nAdds the thing.\n");
        $files->dumpFile($this->folder.'/output/'.RunCheckJob::RESULT, "passed\n");
        $files->dumpFile($this->folder.'/output/'.RunCheckJob::LOG, "ok\n");
        $files->remove($job);
    }

    /**
     * @param array<string, string> $variables
     */
    private function setVariables(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $this->saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null];
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }

    // The production sizing over the remote, because the test's project is not watched; the sent-back head's empty commit fits the limit and the scripted job's commit is past it.
    private function sizingOfTheRemote(): SizePushedHead
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $limits = new ReviewSizeLimits([new ProjectSizeLimit('acme', new ReviewSizeLimit(2))]);

        return new SizePushedHead($this->queries(), $this->watched(), $limits, new ReviewLaneHeads($entities), $this->ledger(), self::createStub(IssueOfChange::class), self::getContainer()->get(MessageBusInterface::class), new MockClock(), new NullLogger());
    }

    private function queries(): MessageBusInterface
    {
        $queries = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $queries);

        return $queries;
    }

    /**
     * @return array<string, array{repository: string, base: string, task: string}>
     */
    private function watched(): array
    {
        return ['acme' => ['repository' => $this->remote->path, 'base' => 'main', 'task' => 'Review the change.']];
    }

    // Shaped as PushRecords and BuildRun record a first build's opening, with a hosted address, because local ids (`project:branch`) have no number.
    private function opened(): void
    {
        $opening = ['project' => 'acme', 'branch' => 'feat/10', 'head' => $this->sentBack, 'change' => self::CHANGE, 'opening' => 'created'];
        $step = ['project' => 'acme', 'task' => '42', 'run' => 'run-1', 'step' => 'pull_request', 'outcome' => 'passed', 'change' => self::CHANGE];
        self::assertTrue($this->ledger()->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode($opening, JSON_THROW_ON_ERROR)))->succeeded());
        self::assertTrue($this->ledger()->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($step, JSON_THROW_ON_ERROR)))->succeeded());
    }

    // As BuildRun records them, because only the two steps of one run say that the pushed head passed its check.
    private function pushedAfterAPassedCheck(): void
    {
        $step = ['project' => 'acme', 'task' => '42', 'run' => 'run-1', 'outcome' => 'passed'];

        foreach ([['step' => 'pre_push_check'], ['step' => 'push', 'branch' => 'feat/10', 'head' => $this->sentBack]] as $fields) {
            self::assertTrue($this->ledger()->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($step + $fields, JSON_THROW_ON_ERROR)))->succeeded());
        }
    }

    private function rework(string $clone = 'clone', int $verbosity = OutputInterface::VERBOSITY_NORMAL): CommandTester
    {
        $kernel = self::$kernel ?? self::bootKernel();
        $tester = new CommandTester(new Application($kernel)->find('intakt:build:rework'));
        $tester->execute(['project' => 'acme', 'number' => '10', '--remote' => $this->remote->path, '--directory' => $this->folder.'/'.$clone, '--image' => 'intakt-job-acme:1'], ['verbosity' => $verbosity]);

        return $tester;
    }

    // The first run in a process of its own, stopped inside its build job until it is told to build on, because only that forces the second request into a build that is still going.
    private function reworkInAnotherProcess(): SecondProcess
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        // Closed before the fork, so each process opens a connection of its own instead of sharing one.
        $entities->getConnection()->close();

        return SecondProcess::forked(function (SecondProcess $process): string {
            self::getContainer()->set(ReadingDuringJobRunner::class, $this->stoppedInTheBuildJob(function () use ($process): void {
                $command = new Process([PHP_BINARY, '-r', 'sleep(120);']);
                $command->start();
                new Filesystem()->dumpFile($this->folder.'/command.pid', (string) ($command->getPid() ?? throw new RuntimeException('The command of the first run did not start.')));
                $process->mark(self::BUILDING);
                $process->waitFor(self::BUILD_ON, self::SECONDS_TO_BUILD);
                $command->stop(0);
            }));

            return $this->rework('first-clone')->getDisplay();
        });
    }

    // Checked before any signal is sent, because posix_kill() with 0 or a negative id signals a whole process group, the test runner included.
    private function pidIn(string $file): int
    {
        $pid = is_file($file) ? file_get_contents($file) : false;

        if (false === $pid || 1 !== preg_match('/^[1-9]\d*$/D', $pid)) {
            self::fail(sprintf('The file "%s" holds no process id.', $file));
        }

        return (int) $pid;
    }

    /**
     * @param Closure(): void $stop
     */
    private function stoppedInTheBuildJob(Closure $stop): JobRunner
    {
        return new readonly class($stop, new ScriptedJobRunner($this->folder.'/output')) implements JobRunner {
            public function __construct(private Closure $stop, private JobRunner $jobs)
            {
            }

            public function run(JobSpec $spec, ?JobWatcher $watcher = null): JobResult
            {
                ($this->stop)();

                return $this->jobs->run($spec, $watcher);
            }
        };
    }

    // The passed task steps after the first build's own run, because every build that starts records one.
    private function startedBuilds(): int
    {
        return count(array_filter(
            array_map(PayloadFields::of(...), [...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]),
            static fn (PayloadFields $fields): bool => ['task', 'passed'] === [$fields->text('step'), $fields->text('outcome')],
        ));
    }

    // The opening row a later push of this install records, because the local forge lists a pull request at the head of its newest one.
    private function listAsOpenWithCi(string $head, string $state): void
    {
        $opening = ['project' => 'acme', 'branch' => 'feat/10', 'head' => $head, 'change' => self::CHANGE, 'opening' => 'updated_own'];
        self::assertTrue($this->ledger()->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode($opening, JSON_THROW_ON_ERROR)))->succeeded());
        new Filesystem()->dumpFile($this->folder.'/ci-runs.json', json_encode([$head => [['name' => 'ci', 'change' => self::CHANGE, 'state' => $state, 'created_at' => '2026-12-01T11:00:00+00:00']]], JSON_THROW_ON_ERROR));
    }

    // No bundle, because docker/job/build.sh hands back a branch without new commits only with the builder's PR.md.
    private function leaveTheHeadUnchanged(string $text): void
    {
        $files = new Filesystem();
        $files->remove($this->folder.'/output/'.RunBuildJob::BUNDLE);
        $files->dumpFile($this->folder.'/output/'.RunBuildJob::PULL_REQUEST_TEXT, $text);
    }

    // Bundled as docker/job/build.sh does, because the hand-back checks read that bundle, not a branch.
    private function bundleAMergeOfTheMovedMain(): void
    {
        $this->moveMain();
        $job = $this->folder.'/merge-job';
        new Process(['git', 'clone', '--quiet', '--branch', 'feat/10', $this->remote->path, $job])->mustRun();
        $files = new Filesystem();
        $files->dumpFile($job.'/b.txt', 'two');
        new Process(['git', 'add', 'b.txt'], $job)->mustRun();
        new Process(['git', ...self::IDENTITY, 'commit', '--quiet', '-m', 'Rework task 42'], $job)->mustRun();
        new Process(['git', ...self::IDENTITY, 'merge', '--quiet', '--no-ff', '-m', 'Merge main', 'origin/main'], $job)->mustRun();
        $files->remove($this->folder.'/output/'.RunBuildJob::BUNDLE);
        new Process(['git', 'bundle', 'create', '--quiet', $this->folder.'/output/'.RunBuildJob::BUNDLE, 'feat/10', '^origin/main'], $job)->mustRun();
        $files->remove($job);
    }

    private function only(LedgerEventKind $kind): RecordedEvent
    {
        $rows = [...$this->ledger()->readOfKind($kind)];
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function holds(): ReworkHolds
    {
        $holds = self::getContainer()->get(ReworkHolds::class);
        self::assertInstanceOf(ReworkHolds::class, $holds);

        return $holds;
    }

    private function moveMain(): string
    {
        $this->remote->commitFile('c.txt', 'three');
        $main = $this->onTheRemote('rev-parse', 'main');
        new Filesystem()->dumpFile($this->folder.'/main', $main);

        return $main;
    }

    private function parkedQuestions(): ParkedQuestions
    {
        $questions = self::getContainer()->get(ParkedQuestions::class);
        self::assertInstanceOf(ParkedQuestions::class, $questions);

        return $questions;
    }

    private function onTheRemote(string ...$arguments): string
    {
        return trim(new Process(['git', ...array_values($arguments)], $this->remote->path)->mustRun()->getOutput());
    }

    private function ledger(): Ledger
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);

        return $ledger;
    }
}
