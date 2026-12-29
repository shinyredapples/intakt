<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Job\Contract\EgressHosts;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobCommand;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\BootState;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FileContent;
use Intakt\Plugin\Forge\Contract\FileNotFoundAtHead;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Contract\RepositoryNotFound;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\UseCase\BootHead\BootStep;
use Intakt\Plugin\LocalGitForge\UseCase\BootHead\InstanceBoot;
use Intakt\Plugin\LocalGitForge\UseCase\BootHead\RefusedDownload;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(InstanceBoot::class)]
#[CoversClass(BootStep::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(EgressHosts::class)]
#[UsesClass(JobCommand::class)]
#[UsesClass(JobEgress::class)]
#[UsesClass(JobEnd::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobInput::class)]
#[UsesClass(JobLimits::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(JobOutputFile::class)]
#[UsesClass(JobOutputRefused::class)]
#[UsesClass(JobRefused::class)]
#[UsesClass(JobResult::class)]
#[UsesClass(JobSpec::class)]
#[UsesClass(RecordingBootJobs::class)]
#[UsesClass(BootOutcome::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(FileContent::class)]
#[UsesClass(FileNotFoundAtHead::class)]
#[UsesClass(ForgeReadFailed::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(LocalGitForge::class)]
#[UsesClass(LocalRepository::class)]
#[UsesClass(NameStatusParser::class)]
#[UsesClass(RefusedDownload::class)]
#[UsesClass(RepositoryNotFound::class)]
final class InstanceBootTest extends TestCase
{
    private const string HARNESS = "<?php\n// main's harness\n";
    private const string IMAGE = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private TemporaryRepository $repository;
    private CommitId $main;
    private string $inputs;

    public function testAHeadWhoseHarnessReportsReadyIsReportedAsBooted(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::booted('{"status":"ready"}'), $head);

        self::assertSame(BootState::Booted, $outcome->state);
        self::assertSame('', $outcome->reason);
    }

    public function testAHeadWhoseHarnessReportsFailedIsReportedAsFailedWithItsReason(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::booted('{"status":"failed","reason":"Unrecognized option \"nope\""}', 1), $head);

        self::assertSame(BootState::Failed, $outcome->state);
        self::assertSame('Unrecognized option "nope"', $outcome->reason);
    }

    public function testTheJobGetsTheSnapshotOfTheHeadAndMainsHarnessNotTheHeadsOwn(): void
    {
        $this->repository->commitFile('bin/instance', "<?php\n// the head's own harness\n");
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $jobs = RecordingBootJobs::booted('{"status":"ready"}');

        $this->bootWith($jobs, $head);

        self::assertSame([true], $jobs->snapshotHadComposerJson);
        self::assertSame([self::HARNESS], $jobs->harnesses);
    }

    public function testTheJobMountsOnlyTheSnapshotAndTheHarnessAndAllowsOnlyTheRegistries(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $jobs = RecordingBootJobs::booted('{"status":"ready"}');

        $this->bootWith($jobs, $head);

        $spec = $jobs->specs[0];
        self::assertSame(self::IMAGE, $spec->image);
        self::assertSame(['/input/snapshot', '/input/instance'], array_map(static fn (JobInput $input): string => $input->containerPath, $spec->inputs));
        self::assertSame(['repo.packagist.org', 'packagist.org', 'api.github.com', 'codeload.github.com', 'github.com'], [...$spec->egress->hosts]);
        self::assertSame(600 + 180 + 60, $spec->limits->seconds);
    }

    public function testAJobThatPassesItsTimeLimitIsAFailedBoot(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::answering([], JobCause::TimedOut), $head);

        self::assertSame(BootState::Failed, $outcome->state);
        self::assertSame('The boot job ended with timed_out.', $outcome->reason);
    }

    public function testAJobKilledForMemoryIsAFailedBoot(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::answering([], JobCause::MemoryKilled), $head);

        self::assertSame(BootState::Failed, $outcome->state);
    }

    public function testAnInstallThatPassesItsTimeLimitIsAFailedBootNamingTheLimit(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::InstallTimedOut), $head);

        self::assertSame([BootState::Failed, 'composer install passed its time limit of 600 seconds.'], [$outcome->state, $outcome->reason]);
    }

    public function testAHarnessThatPassesItsTimeLimitIsAFailedBootNamingTheLimit(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::BootTimedOut), $head);

        self::assertSame([BootState::Failed, 'bin/instance passed its time limit of 180 seconds.'], [$outcome->state, $outcome->reason]);
    }

    public function testAnInstallThatFailsIsAFailedBootWithComposersMessage(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::InstallFailed, ['install.log' => "the lock file does not match\n"]), $head);

        self::assertSame([BootState::Failed, 'composer install failed: the lock file does not match'], [$outcome->state, $outcome->reason]);
        self::assertFalse($outcome->downloadRefused);
    }

    public function testAnInstallThatEndedOnARefusedDownloadIsAFailedBootMarkedAsSuch(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $log = ComposerLog::answered('HTTP/2 429 ');

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::InstallFailed, ['install.log' => $log]), $head);

        self::assertSame([BootState::Failed, 'composer install failed: '.trim($log), true], [$outcome->state, $outcome->reason, $outcome->downloadRefused]);
    }

    // The head's code can write both texts, so outside a failed install a claimed 429 must buy nothing.
    public function testARefusedDownloadClaimedAtALaterStepIsNotMarked(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $log = ComposerLog::answered('HTTP/2 429 ');
        $line = json_encode(['status' => 'failed', 'reason' => $log], JSON_THROW_ON_ERROR);

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::HarnessExitedNonZero, ['install.log' => $log, 'boot-status' => $line]), $head);

        self::assertSame([BootState::Failed, false], [$outcome->state, $outcome->downloadRefused]);
    }

    public function testAComposerThatCannotRunIsACrashOfTheBootStepNotAFailureOfTheHead(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::InstallCouldNotRun, ['install.log' => 'composer: not found']), $head);

        self::assertSame([BootState::Crashed, 'composer could not run: composer: not found'], [$outcome->state, $outcome->reason]);
    }

    public function testAHeadWhoseBinIsNotAPlainFolderIsAFailedBoot(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::BinNotPlain), $head);

        self::assertSame(BootState::Failed, $outcome->state);
        self::assertStringContainsString('bin that is not a plain folder', $outcome->reason);
    }

    public function testAJobThatExitsWithACodeThatIsNoStepIsACrash(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::answering([], JobCause::Exited, 0), $head);

        self::assertSame([BootState::Crashed, 'The boot job exited with 0, which is no step of its script.'], [$outcome->state, $outcome->reason]);
    }

    public function testVerdictFilesTheCommitPlantedInTheOutputDoNotOverruleTheStepOfTheExitCode(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $planted = ['boot-result' => "booted-run\n", 'boot-exit' => "0\n", 'boot-status' => "{\"status\":\"ready\"}\n", 'install.log' => "broken\n"];

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::InstallFailed, $planted), $head);

        self::assertSame([BootState::Failed, 'composer install failed: broken'], [$outcome->state, $outcome->reason]);
    }

    public function testAJobThatCouldNotPlaceItsInputsIsACrash(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::NotPrepared), $head);

        self::assertSame([BootState::Crashed, 'The boot job could not place the snapshot or the harness in its work area.'], [$outcome->state, $outcome->reason]);
    }

    public function testAJobThatCouldNotClearItsOutputIsACrash(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::OutputNotCleared, ['boot-status' => "{\"status\":\"ready\"}\n"]), $head);

        self::assertSame(BootState::Crashed, $outcome->state);
    }

    public function testAHarnessThatReportsNoStatusLineIsACrash(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::booted('log only'), $head);

        self::assertSame([BootState::Crashed, 'bin/instance reported no status line.'], [$outcome->state, $outcome->reason]);
    }

    public function testAHarnessThatReportsAStatusItDoesNotDefineIsACrash(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::booted('{"status":"maybe"}'), $head);

        self::assertSame([BootState::Crashed, 'bin/instance reported a status line it does not define: {"status":"maybe"}'], [$outcome->state, $outcome->reason]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function statusLinesOutsideTheContract(): iterable
    {
        yield 'ready with an undefined mode' => ['{"status":"ready","mode":"bogus"}'];
        yield 'ready with an extra key' => ['{"status":"ready","extra":1}'];
        yield 'failed with an empty reason' => ['{"status":"failed","reason":""}'];
        yield 'failed with an extra key' => ['{"status":"failed","reason":"broken","extra":1}'];
        yield 'failed with an undefined mode' => ['{"status":"failed","mode":"bogus","reason":"broken"}'];
        yield 'two status lines' => ["{\"status\":\"ready\"}\n{\"status\":\"ready\"}"];
    }

    #[DataProvider('statusLinesOutsideTheContract')]
    public function testAHarnessThatReportsAStatusLineOutsideTheContractIsACrash(string $line): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::booted($line), $head);

        self::assertSame(BootState::Crashed, $outcome->state, $outcome->reason);
    }

    public function testAHarnessThatReportsReadyInWorkerModeIsBooted(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::booted('{"status":"ready","mode":"worker"}'), $head);

        self::assertSame(BootState::Booted, $outcome->state, $outcome->reason);
    }

    public function testAHarnessThatReportsFailedInWorkerModeIsFailedWithItsReason(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::booted('{"status":"failed","mode":"worker","reason":"no port"}', 1), $head);

        self::assertSame([BootState::Failed, 'no port'], [$outcome->state, $outcome->reason]);
    }

    public function testAReadyLineTheCommitWroteOverTheStatusOfAHarnessThatExitedWithAnErrorIsStillAFailedBoot(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::booted('{"status":"ready"}', 1), $head);

        self::assertSame([BootState::Failed, 'bin/instance exited with an error; its status line: {"status":"ready"}'], [$outcome->state, $outcome->reason]);
    }

    public function testAHarnessThatExitedWithAnErrorWithoutAStatusLineIsAFailedBoot(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::booted('', 1), $head);

        self::assertSame([BootState::Failed, 'bin/instance exited with an error and reported no status line.'], [$outcome->state, $outcome->reason]);
    }

    public function testAFailureLineCutAtTheScriptsLengthLimitIsStillAFailedBoot(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $line = substr(json_encode(['status' => 'failed', 'reason' => str_repeat('error details ', 400)], JSON_THROW_ON_ERROR), 0, 4000);

        $outcome = $this->bootWith(RecordingBootJobs::booted($line, 1), $head);

        self::assertSame(BootState::Failed, $outcome->state);
        self::assertStringStartsWith('bin/instance exited with an error; its status line: {"status":"failed","reason":"error details', $outcome->reason);
    }

    public function testARunnerThatRefusesTheJobIsACrashRatherThanAnException(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $jobs = new RecordingBootJobs(static fn (): JobResult => throw JobRefused::forLimits());

        $outcome = $this->bootWith($jobs, $head);

        self::assertSame(BootState::Crashed, $outcome->state);
    }

    public function testAnOutputTheRunnerRefusesIsACrashNamingTheRefusal(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $jobs = new RecordingBootJobs(static fn (): JobResult => throw JobOutputRefused::notAPlainFile('boot-status'));

        $outcome = $this->bootWith($jobs, $head);

        self::assertSame([BootState::Crashed, 'The job output "boot-status" is not a plain file; links and folders are refused.'], [$outcome->state, $outcome->reason]);
    }

    public function testAJobWhoseStartCheckFailedIsACrashNotAFailureOfTheHead(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->bootWith(RecordingBootJobs::reaching(BootStep::StartCheckFailed), $head);

        self::assertSame([BootState::Crashed, 'The boot job\'s start check failed, so the commit was not installed.'], [$outcome->state, $outcome->reason]);
    }

    public function testTheCommitBootsInTheImageIdItsTargetNames(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $jobs = RecordingBootJobs::booted('{"status":"ready"}');

        $outcome = $this->bootWith($jobs, $head);

        self::assertSame(BootState::Booted, $outcome->state, $outcome->reason);
        self::assertSame([self::IMAGE], array_map(static fn (JobSpec $spec): string => $spec->image, $jobs->specs));
    }

    public function testTheJobsInputsAreStagedUnderTheInputsFolderNotInTheTemporaryDirectory(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $jobs = RecordingBootJobs::booted('{"status":"ready"}');

        $this->bootWith($jobs, $head);

        foreach ($jobs->specs[0]->inputs as $input) {
            self::assertStringStartsWith(realpath($this->inputs).'/boot-', $input->hostPath);
        }
    }

    public function testTheHarnessFileOfTheJobIsRemovedAfterTheBootWhateverItsOutcome(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $this->bootWith(new RecordingBootJobs(static fn (): JobResult => throw JobRefused::forLimits()), $head);
        $this->bootWith(RecordingBootJobs::booted('{"status":"ready"}'), $head);

        self::assertSame([], array_values(array_diff((array) scandir($this->inputs), ['.', '..'])));
    }

    public function testAHeadThatIsNotInTheRepositoryIsACrashRatherThanAnException(): void
    {
        $jobs = RecordingBootJobs::booted('{"status":"ready"}');

        $outcome = $this->bootWith($jobs, str_repeat('a', 40));

        self::assertSame(BootState::Crashed, $outcome->state);
        self::assertStringContainsString('git worktree failed', $outcome->reason);
        self::assertSame([], $jobs->specs);
    }

    public function testAMainWithoutAHarnessIsACrashWithoutStartingAJob(): void
    {
        $head = $this->repository->removeFile('bin/instance');
        $jobs = RecordingBootJobs::booted('{"status":"ready"}');

        $outcome = $this->boot($jobs)->of($this->at($head), new CommitId($head));

        self::assertSame(BootState::Crashed, $outcome->state);
        self::assertStringContainsString('There is no file "bin/instance"', $outcome->reason);
        self::assertSame([], $jobs->specs);
    }

    public function testAMainWhoseHarnessIsBinaryIsACrashWithoutStartingAJob(): void
    {
        $harness = $this->repository->commitFile('bin/instance', "<?php\0");
        $jobs = RecordingBootJobs::booted('{"status":"ready"}');

        $outcome = $this->boot($jobs)->of($this->at($harness), new CommitId($harness));

        self::assertSame([BootState::Crashed, 'bin/instance is a binary file of 6 bytes, not a harness.'], [$outcome->state, $outcome->reason]);
        self::assertSame([], $jobs->specs);
    }

    public function testAMissingRepositoryIsACrashRatherThanAnException(): void
    {
        $target = new BootAt('alpha', new ChangeSource($this->repository->path.'-missing', 'main'), $this->main, self::IMAGE);

        $outcome = $this->boot(RecordingBootJobs::booted('{"status":"ready"}'))->of($target, $this->main);

        self::assertSame(BootState::Crashed, $outcome->state);
        self::assertStringContainsString('is not a directory', $outcome->reason);
    }

    public function testTheSnapshotOfTheHeadIsRemovedAfterTheBoot(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $this->bootWith(RecordingBootJobs::booted('{"status":"ready"}'), $head);

        self::assertCount(1, $this->repository->worktrees());
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('composer.json', '{"name": "intakt-test/boot"}');
        $this->main = new CommitId($this->repository->commitFile('bin/instance', self::HARNESS));
        $this->repository->checkoutNewBranch('feature');
        $this->inputs = $this->repository->path.'-inputs';
        mkdir($this->inputs);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->inputs);
        $this->repository->remove();
    }

    private function bootWith(RecordingBootJobs $jobs, string $head): BootOutcome
    {
        return $this->boot($jobs)->of($this->at($head), $this->main);
    }

    private function boot(RecordingBootJobs $jobs): InstanceBoot
    {
        return new InstanceBoot($jobs, new Filesystem(), dirname(__DIR__, 3).'/docker/job/boot.sh', $this->inputs);
    }

    private function at(string $head): BootAt
    {
        return new BootAt('alpha', new ChangeSource($this->repository->path, 'main'), new CommitId($head), self::IMAGE);
    }
}
