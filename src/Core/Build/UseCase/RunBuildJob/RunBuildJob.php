<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Build\Contract\BuildProviders;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\BuildRemainder;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\ContextFigures;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Build\Domain\GatesAtOnce;
use Intakt\Core\Build\Domain\QuestionRefused;
use Intakt\Core\Build\Domain\RemainderRefused;
use Intakt\Core\Build\Domain\SessionConversation;
use Intakt\Core\Build\Domain\SessionModel;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\EgressHosts;
use Intakt\Core\Job\Contract\EgressLogin;
use Intakt\Core\Job\Contract\HeldLogin;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobCommand;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\VendorLimit;
use Intakt\Plugin\Gate\Contract\Gate;
use InvalidArgumentException;
use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

final readonly class RunBuildJob
{
    public const string CLONE = '/input/clone';

    public const string PROMPT = '/input/prompt.md';

    public const string BUNDLE = 'handback.bundle';

    public const string PULL_REQUEST_TEXT = 'pull-request.md';

    public const string QUESTION = 'question.json';

    public const string REMAINDER = 'remainder.json';

    public const string LOG = 'build.log';

    // Apart from the log, because the log is printed when a build fails and the session's stream holds its tool results: the build script hands back only the id and usage of each message.
    public const string USAGE = 'usage.log';

    // Apart from the usage, because build.sh writes it from the stream only after the session, so a job killed during it hands back usage without these figures.
    public const string CONTEXT = 'context.log';

    // Without the tool results, because they must not leave the job; for the account that continues the build after a vendor limit.
    public const string CONVERSATION = 'conversation.log';

    // Written by build.sh while the session runs, so the watch of the running build sees its commits' content, whether a command of the session runs and fingerprints of its last tool steps, which the bundle shows only once the session ended.
    public const string PROGRESS = 'progress';

    // An exit code, because a builder that can plant files in the output can plant any marker there too, but cannot set the script's exit code.
    public const int OUTPUT_NOT_CLEARED = 3;

    // An exit code for the same reason: a remainder the script could not collect must not read as none, or the smaller bundle would be pushed and the work left out lost.
    public const int REMAINDER_NOT_COLLECTED = 4;

    // An exit code of its own, because the CLI never ran then, and an empty output alone would read as a build that made no commit.
    public const int NO_GATEWAY_PASS = 5;

    // Beyond the allowance for the script's cleanup and bundle, so the runner's kill, which keeps no output, is a backstop that never fires first.
    public const int SECONDS = self::ALLOWANCE_SECONDS + 600;

    // Covers a failed listing too, because the exception does not say which refusal it was.
    private const string REFUSED_OUTPUT = "no result: the runner refused the job's output: it could not be listed, or an entry in it is not a plain file or could not be read, or it passed the limit on entries or bytes\n";

    // Appended to the outcome's log and not to build.log, because that file counts toward the same limits.
    private const string CONVERSATION_LEFT_OUT = "no conversation is handed back: it did not fit the limits on the job's output\n";

    private const int MEMORY_BYTES = 4 * 1024 ** 3;

    private const float CPUS = 2.0;

    // Fixed, because sizing the limits for each task is plan task T60 (#342); the CLI ends its session after this many turns.
    private const int MAX_TURNS = 100;

    // Below the job's own limit, because the runner's kill keeps no output, while the script's cut still bundles what the session committed.
    private const int ALLOWANCE_SECONDS = BuildLimits::SESSION_SECONDS;

    private int $toolTimeLimitSeconds;

    public function __construct(
        private TierResolver $tiers,
        private DeveloperPrompt $prompts,
        private JobRunner $jobs,
        private Gate $gate,
        private GatesAtOnce $gatesAtOnce,
        #[Autowire(param: BuildServices::TOOL_TIME_LIMIT)]
        mixed $toolTimeLimitSeconds,
        private Filesystem $filesystem,
        #[Autowire('%kernel.project_dir%/docker/job/build.sh')]
        private string $buildScript,
        #[Autowire('%kernel.project_dir%/docker/job/precheck.sh')]
        private string $precheckScript,
        // Under the project folder like the jobs' output directories, because the engine mounts host paths.
        #[Autowire('%kernel.project_dir%/var/prompts')]
        private string $promptFolder,
        private RecordedBuildStops $stops,
        public BuildLimits $limits,
        private IsolatedSessionLog $sessionLog,
        private BuildJobObserver $observer,
        private BuildStopRule $stopRule,
        private RejectedBuildLogin $rejectedLogin,
        /** @var array<string, string> */
        #[Autowire(param: BuildServices::CLI_HOSTS)]
        private array $cliHosts,
    ) {
        // Checked as given, because the compiled container would turn a YAML true into a one-second limit before a typed parameter saw it.
        if (!is_int($toolTimeLimitSeconds)) {
            throw new InvalidArgumentException(sprintf('The Developer\'s tool time limit must be a whole number of seconds, not %s.', get_debug_type($toolTimeLimitSeconds)));
        }
        // Below the allowance, because a tool call that outlives the session is cut with it anyway.
        if ($toolTimeLimitSeconds < 1 || $toolTimeLimitSeconds >= self::ALLOWANCE_SECONDS) {
            throw new InvalidArgumentException(sprintf('The Developer\'s tool time limit must be at least 1 second and below the session\'s allowance of %d seconds, not %d.', self::ALLOWANCE_SECONDS, $toolTimeLimitSeconds));
        }
        $this->toolTimeLimitSeconds = $toolTimeLimitSeconds;
    }

    /**
     * @throws BuildCloneIsNoFolder
     * @throws IOException
     * @throws TierResolutionFailure
     * @throws UnsupportedBuildProvider
     * @throws BuildLoginNotProtected
     * @throws JobRefused
     * @throws BuildJobEndFailed
     */
    #[NoDiscard]
    public function run(BuildJob $job): BuildJobOutcome
    {
        return $this->ran($job)->of($job);
    }

    // For a caller that picks a login, because the login must be of the tier's provider and a tier no CLI runs starts no job.
    /**
     * @throws TierResolutionFailure
     * @throws UnsupportedBuildProvider
     */
    #[NoDiscard]
    public function providerFor(string $project, Tier $tier): Provider
    {
        return $this->modelFor($project, $tier)->provider;
    }

    private function ran(BuildJob $job): BuildJobOutcome
    {
        $model = $this->modelFor($job->project, $job->tier);
        $cli = BuildCli::signedIn($model, $job->login, $this->cliHosts);
        $sessionModel = new SessionModel($model->provider, $model->model, $job->tier);
        $login = $cli->login;
        $clone = new JobInput($this->folder($job->clone), self::CLONE);
        // The command and the builder's check are taken before the prompt file exists, so a script that cannot be read leaves no prompt behind.
        $command = $this->commandOf($job, $cli);
        $precheck = $this->precheckInput();
        $prompt = $this->emptyPromptFile();

        $cause = null;
        $reachedRunner = false;
        $promptRemoved = false;

        try {
            // Written and turned into the spec inside the try, because once the prompt file exists every failure must remove it, a failed write and a refused input included.
            $this->filesystem->appendToFile($prompt, $this->prompts->textFor($job->brief));
            $heldLogin = $login instanceof EgressLogin ? new HeldLogin($login->token()) : null;
            $spec = new JobSpec(
                $job->jobId(),
                $job->image,
                $command,
                [$clone, new JobInput($prompt, self::PROMPT), $precheck],
                new JobLimits(self::MEMORY_BYTES, self::CPUS, self::SECONDS),
                $this->egressFor($cli),
                heldLogin: $heldLogin,
                optionalOutput: self::CONVERSATION,
            );
            // Set only here, so whatever fails before the runner is called, of any exception class, never reads the cause.
            $reachedRunner = true;
            $outcome = $this->outcomeOfRunning($job, $spec, $clone->hostPath);
        } catch (JobRefused $failure) {
            // Cleared, because a job the runner refused never started, so the cause belongs to the build that holds the branch's job id.
            $reachedRunner = false;

            throw $failure;
        } catch (DockerEngineFailed|JobEventNotRecorded $failure) {
            // Passed on unchanged and without reading the cause, because the gate's registry lookup fails before the runner is called, so the cause is another build's.
            if (!$reachedRunner) {
                throw $failure;
            }
            // Read here and cleared for the finally, so the cause is still read once and reaches the failed build_job row with the failure.
            $reachedRunner = false;
            $end = BuildJobEndFailed::after($failure, $this->stops->causeFor($job), $sessionModel);
            $this->removeQuietly($prompt);
            $promptRemoved = true;

            throw $end;
        } finally {
            // Read only for a job the runner was called with and did not refuse, also when that job failed, so its cause never reaches the branch's next build; read before the prompt is removed, so a failed removal cannot keep it.
            if ($reachedRunner) {
                $cause = $this->stops->causeFor($job);
            }
            if (!$promptRemoved) {
                $this->filesystem->remove($prompt);
            }
        }

        return $outcome->stoppedFor($cause)->ranOn($sessionModel);
    }

    /**
     * @throws TierResolutionFailure
     * @throws UnsupportedBuildProvider
     */
    private function modelFor(string $project, Tier $tier): ResolvedModel
    {
        $resolved = $this->tiers->resolve($project, $tier);

        if (!in_array($resolved->provider, BuildProviders::ALL, true)) {
            throw new UnsupportedBuildProvider($project, $tier, $resolved->provider);
        }

        return $resolved;
    }

    private function folder(string $path): string
    {
        $absolute = realpath($path);

        if (false === $absolute || !is_dir($absolute)) {
            throw BuildCloneIsNoFolder::at($path);
        }

        return $absolute;
    }

    private function commandOf(BuildJob $job, BuildCli $cli): JobCommand
    {
        return new JobCommand('/bin/sh', '-c', $this->filesystem->readFile($this->buildScript), 'intakt-build', self::CLONE, self::PROMPT, $job->branch, $cli->model, (string) self::MAX_TURNS, (string) self::ALLOWANCE_SECONDS, (string) $this->gatesAtOnce->loweringTheDefaultOfAJobWith(self::CPUS, self::MEMORY_BYTES), (string) $this->toolTimeLimitSeconds, ...$cli->arguments());
    }

    // Checked before the mount, because an engine may make a missing host path an empty folder, and the builder would then miss its check without being told.
    private function precheckInput(): JobInput
    {
        $script = realpath($this->precheckScript);

        if (false === $script || !is_file($script) || !is_readable($script)) {
            throw new IOException(sprintf('The Developer\'s check script "%s" is not a readable file.', $this->precheckScript), path: $this->precheckScript);
        }

        return new JobInput($script, DeveloperPrompt::PRECHECK);
    }

    // A file of its own for each run, readable by the orchestrator's user only, so two builds never share one.
    private function emptyPromptFile(): string
    {
        $this->filesystem->mkdir($this->promptFolder, 0o700);

        return $this->filesystem->tempnam($this->promptFolder, 'prompt-', '.md');
    }

    // The vendor's host allowlisted with the gate's registries, because the builder also installs the project's dependencies.
    private function egressFor(BuildCli $cli): JobEgress
    {
        $egress = JobEgress::to(new EgressHosts($cli->host, ...$this->gate->registryHosts()));

        return $cli->login instanceof EgressLogin ? $egress->signedInWith($cli->login) : $egress;
    }

    private function outcomeOfRunning(BuildJob $job, JobSpec $spec, string $clone): BuildJobOutcome
    {
        $watch = new RunningBuildWatch($job, $this->limits, $this->stopRule, $this->stops, $this->sessionLog, $this->observer);

        try {
            $result = $this->jobs->run($spec, $watch);
        } catch (JobOutputRefused) {
            // The reason is fixed because the job's log is part of what was refused, its standard error is the builder's to write, and the runner's message quotes a name the builder chose.
            return new BuildJobOutcome(BuildVerdict::NoResult, log: self::REFUSED_OUTPUT);
        }

        // Whatever the verdict, because the vendor refuses the login to the next build too.
        $this->rejectedLogin->takeOutAfter($result, $job->login);
        $watch->recordTheStopShownIn($result->output);

        // Read whatever the verdict, because a session cut, killed or ended without a bundle still spent its tokens; the script writes the file as the session runs, so a job the runner killed at its deadline has one too.
        $usage = $this->sessionLog->usageIn($result->output->contents(self::USAGE) ?? '');

        return $this->outcomeOf($result)->withUsage($usage)->withContext($this->contextIn($result->output))->limitedBy($this->limitIn($result))->withTheLoginAnswerOf($result)->observedAs($this->observer->observe($result->output, $usage, $clone));
    }

    // A failed removal is dropped only here, because the job-end failure carries the stop cause the row must keep, and the prompt is a scratch file.
    private function removeQuietly(string $prompt): void
    {
        try {
            $this->filesystem->remove($prompt);
        } catch (IOExceptionInterface) {
        }
    }

    private function outcomeOf(JobResult $result): BuildJobOutcome
    {
        $log = $this->logIn($result->output);

        return match ($result->end->cause) {
            JobCause::MemoryKilled => new BuildJobOutcome(BuildVerdict::MemoryKilled, log: $log),
            JobCause::TimedOut => new BuildJobOutcome(BuildVerdict::TimedOut, log: $log),
            // The builder cannot set the script's exit code, so the codes that say its files may still be in the output, its remainder was lost or its login gateway had no pass are trusted; what a build hands back is read from the output only.
            JobCause::Exited => match ($result->end->exitCode) {
                self::OUTPUT_NOT_CLEARED => new BuildJobOutcome(BuildVerdict::NoResult, log: $this->withLineEnd($log)."no result: the build script could not clear the job's output\n"),
                self::REMAINDER_NOT_COLLECTED => new BuildJobOutcome(BuildVerdict::RemainderNotCollected, log: $log),
                self::NO_GATEWAY_PASS => new BuildJobOutcome(BuildVerdict::NoGatewayPass, log: $log),
                default => $this->handedBack($result->output, $log),
            },
        };
    }

    private function logIn(JobOutput $output): string
    {
        $log = $output->contents(self::LOG) ?? '';

        return self::CONVERSATION === $output->leftOut ? $this->withLineEnd($log).self::CONVERSATION_LEFT_OUT : $log;
    }

    // The builder's last line may lack its end, and the trusted line that follows must stand on a line of its own.
    private function withLineEnd(string $log): string
    {
        return '' === $log || str_ends_with($log, "\n") ? $log : $log."\n";
    }

    private function handedBack(JobOutput $output, string $log): BuildJobOutcome
    {
        $question = $output->contents(self::QUESTION);

        if (null !== $question) {
            return $this->asked($question, $log);
        }

        $bundle = $output->contents(self::BUNDLE);
        $text = $output->contents(self::PULL_REQUEST_TEXT);

        if (null === $bundle) {
            return new BuildJobOutcome(
                BuildVerdict::NoCommits,
                pullRequestText: $text,
                log: $log,
            );
        }

        if (null === $text) {
            return new BuildJobOutcome(BuildVerdict::NoPullRequestText, $bundle, log: $log);
        }

        $built = new BuildJobOutcome(BuildVerdict::Built, $bundle, $text, $log);
        $remainder = $output->contents(self::REMAINDER);

        return null === $remainder ? $built : $this->withRemainder($built, $remainder);
    }

    private function asked(string $text, string $log): BuildJobOutcome
    {
        try {
            return new BuildJobOutcome(
                BuildVerdict::Asked,
                log: $log,
                question: BuildQuestion::fromHandedBack($text),
            );
        } catch (QuestionRefused $refusal) {
            return new BuildJobOutcome(BuildVerdict::QuestionRefused, log: $log.'question refused: '.$refusal->getMessage()."\n");
        }
    }

    // A refused remainder ends the job as refused, because a bundle whose left-out work cannot be filed would lose that work once it is pushed.
    private function withRemainder(BuildJobOutcome $built, string $remainder): BuildJobOutcome
    {
        try {
            return $built->withRemainder(BuildRemainder::fromHandedBack($remainder));
        } catch (RemainderRefused $refusal) {
            return new BuildJobOutcome(BuildVerdict::RemainderRefused, log: $built->log.'remainder refused: '.$refusal->getMessage()."\n");
        }
    }

    private function contextIn(JobOutput $output): ?ContextFigures
    {
        $context = $output->contents(self::CONTEXT);

        return null === $context ? null : ContextFigures::fromHandedBack($context);
    }

    private function limitIn(JobResult $result): ?AccountLimit
    {
        return $result->vendorLimit instanceof VendorLimit ? new AccountLimit($result->vendorLimit->resetsAt, SessionConversation::fromHandedBack($result->output->contents(self::CONVERSATION))) : null;
    }
}
