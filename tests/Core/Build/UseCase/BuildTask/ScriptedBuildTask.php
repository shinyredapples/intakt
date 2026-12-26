<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Budget\Contract\WeeklyBuildShares;
use Intakt\Core\Budget\Contract\WeeklyUseMeter;
use Intakt\Core\Build\Contract\BuildRouting;
use Intakt\Core\Build\Contract\SplitUmbrellas;
use Intakt\Core\Build\Contract\TierChoice;
use Intakt\Core\Build\Contract\TierReason;
use Intakt\Core\Build\Contract\UmbrellaTasks;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Build\Domain\GatesAtOnce;
use Intakt\Core\Build\UseCase\BuildTask\BuildChangeSize;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\BuildTask\ClaimRunLock;
use Intakt\Core\Build\UseCase\BuildTask\EarlierBuildJobs;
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
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobObserver;
use Intakt\Core\Build\UseCase\RunBuildJob\BundleTrees;
use Intakt\Core\Build\UseCase\RunBuildJob\ChangedFiles;
use Intakt\Core\Build\UseCase\RunBuildJob\IsolatedSessionLog;
use Intakt\Core\Build\UseCase\RunBuildJob\RecordedBuildStops;
use Intakt\Core\Build\UseCase\RunBuildJob\RejectedBuildLogin;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\StrippedBlobs;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\GitStream;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckJobs;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBackChecks;
use Intakt\Core\HandBack\Contract\MissingEvidenceItems;
use Intakt\Core\HandBack\Contract\PullRequestTextOutcome;
use Intakt\Core\HandBack\Contract\PullRequestTextRound;
use Intakt\Core\HandBack\Contract\PullRequestTextVerdict;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use Intakt\Tests\Core\Ai\Infrastructure\NoCooldowns;
use Intakt\Tests\Core\Build\OneLogin;
use Intakt\Tests\Core\Build\ParkedTaskTable;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Core\Build\ScriptedJobRunner;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// The real build of task 7 with everything outside the process scripted, so each test of a claimed build drives the same parts to each of its ends.
trait ScriptedBuildTask
{
    private const string SCRIPT = __DIR__.'/../../../../../docker/job/build.sh';
    private const string PRECHECK = __DIR__.'/../../../../../docker/job/precheck.sh';

    private string $folder = '';

    private LockFactory $locks;

    private int $reads = 0;

    private bool $firstReadFails = false;

    /** @var list<string> */
    private array $mirroredFrom = [];

    /** @var list<array{string, string}> */
    private array $clonedInto = [];

    /** @var list<string> */
    private array $jobImages = [];

    /** @var list<SlotClaim> */
    private array $probedWhileCloned = [];

    /** @var list<bool> */
    private array $runningWhileCloned = [];

    private ListedIssue $issue;

    private bool $cloneFails = false;

    private string $remoteCheckedAgainst = 'acme/alpha';

    private function prepareBuildParts(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-build-claimed-task-'.bin2hex(random_bytes(6));
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::BUNDLE, 'BUNDLE');
        new Filesystem()->dumpFile($this->folder.'/output/'.RunBuildJob::PULL_REQUEST_TEXT, "feat: task 7\n");
        $this->locks = new LockFactory(new InMemoryStore());
        $this->issue = Issues::task(7);
    }

    private function removeBuildParts(): void
    {
        new Filesystem()->remove($this->folder);
    }

    // The same parts as BuildTaskCommandTest's, with a checkout and a job runner that keep what they were given.
    private function buildTask(InMemoryLedger $ledger): BuildTask
    {
        $checkout = $this->recordingCheckout();
        $routing = self::createStub(BuildRouting::class);
        $routing->method('tierFor')->willReturn(new TierChoice(Tier::Standard, TierReason::Default));
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('resolve')->willReturn(new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'));
        $builds = new RunBuildJob($tiers, new DeveloperPrompt(new Fence(), new PromptCut(new Fence())), $this->imageRecordingRunner(), new PhpGate(), new GatesAtOnce(12, 1), 1500, new Filesystem(), self::SCRIPT, self::PRECHECK, $this->folder.'/prompts', new RecordedBuildStops(), new BuildLimits(1, 1, 1, 1, 3000), new IsolatedSessionLog(__DIR__.'/../../../../../vendor/autoload.php'), new BuildJobObserver(new MockClock(), new BundleTrees(new HardenedGit(), new Filesystem(), new ChangedFiles(), new StrippedBlobs(), new GitStream())), new BuildStopRule(new MockClock()), new RejectedBuildLogin(new NoCooldowns(), new NullLogger()));
        $checks = self::createStub(HandBackChecks::class);
        $checks->method('check')->willReturn(new AcceptedHandBack(null, str_repeat('a', 40), 0));
        $checkJobs = self::createStub(CheckJobs::class);
        $checkJobs->method('run')->willReturn(new CheckJobOutcome(CheckVerdict::Passed, log: "ok\n"));
        $files = new HandBackFile($checkout, new Filesystem(), $this->folder.'/hand-backs');
        $branches = self::createStub(BranchPush::class);
        $branches->method('push')->willReturn(new PushedBranch(str_repeat('b', 40), 'refs/heads/main', changeRecords: 0));
        $branches->method('openChange')->willReturn(new ChangeId('https://github.com/acme/alpha/pull/1'));
        $parked = new ParkedTasks(ParkedTaskTable::inMemory(), $ledger, self::createStub(ManagerRegistry::class), new MockClock());
        $texts = self::createStub(PullRequestTextRound::class);
        $texts->method('route')->willReturn(new PullRequestTextOutcome(PullRequestTextVerdict::Passed, 0, new MissingEvidenceItems(), 0));
        $mirror = self::createStub(BuildCheckout::class);
        $mirror->method('mirrorOf')->willReturn($this->folder);
        $umbrellas = self::createStub(SplitUmbrellas::class);
        $umbrellas->method('of')->willReturn(new UmbrellaTasks());
        $steps = new ReadBackLedger($ledger);
        $forge = self::createStub(OpenChanges::class);
        $forge->method('listOpen')->willReturn(OpenChangeListing::listed([], null));
        $checkedAgainst = self::createStub(ConfiguredRepositories::class);
        $checkedAgainst->method('nameOf')->willReturn($this->remoteCheckedAgainst);
        $issues = self::createStub(IssueReads::class);
        $issues->method('readOpen')->willReturnCallback(fn (): ListedIssue => 1 === ++$this->reads && $this->firstReadFails ? throw new RuntimeException('Transient local read failure') : $this->issue);
        $admission = new TaskAdmission($issues, $umbrellas, new OpenPullRequestOfTask($steps, $forge));

        return new BuildTask($admission, $checkout, $routing, $builds, new HandBackCheck($checkout, $checks, $files, new BuildChangeSize(new HardenedGit(), __DIR__.'/../../Fixtures/size-within-target.sh')), new PrePushCheck($checkJobs, $files, new NoRegressionTests(), new NullLogger()), new PullRequestTextCheck($mirror, $texts), new PushStep($branches, $checkout), $parked, new PullRequestStep($branches, $checkout), $steps, new PushRemoteCheck($checkedAgainst), new LockFactory(new InMemoryStore()), new EarlierBuildJobs($steps), new FileBuildRemainder(self::createStub(TaskParts::class)), new OneLogin(), new WeeklyShareOfBuild(self::createStub(WeeklyUseMeter::class), self::createStub(WeeklyBuildShares::class), self::createStub(ManagerRegistry::class), new NullLogger()));
    }

    private function recordingCheckout(): BuildCheckout
    {
        $checkout = self::createStub(BuildCheckout::class);
        $checkout->method('updateMirror')->willReturnCallback(function (string $project, string $remote): void {
            $this->mirroredFrom[] = $remote;
        });
        $checkout->method('makeClone')->willReturnCallback(function (string $project, string|BranchHead $branch, string $directory): void {
            if ($this->cloneFails) {
                throw BuildCheckoutFailed::because(new RuntimeException('The remote hung up.'));
            }

            $this->clonedInto[] = [$branch instanceof BranchHead ? $branch->branch : $branch, $directory];
            $this->runningWhileCloned = array_map(fn (SlotClaim $claim): bool => new ClaimRunLock($this->locks)->isRunning($claim), $this->probedWhileCloned);
            new Filesystem()->mkdir($directory);
        });

        return $checkout;
    }

    private function imageRecordingRunner(): JobRunner
    {
        $scripted = new ScriptedJobRunner($this->folder.'/output');
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec, ?JobWatcher $watcher = null) use ($scripted): JobResult {
            $this->jobImages[] = $spec->image;

            return $scripted->run($spec, $watcher);
        });

        return $runner;
    }
}
