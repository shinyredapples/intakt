<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use DateTimeInterface;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\CodexAccountErrors;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Build\Contract\BuildLoginFiles;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\EgressHosts;
use Intakt\Core\Job\Contract\EgressLogin;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobCommand;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use InvalidArgumentException;
use NoDiscard;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use SplFileInfo;
use SplFileObject;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Exception\AccessDeniedException;
use Symfony\Component\Finder\Finder;
use Throwable;

final readonly class ReviewJob
{
    public const string CHECKOUT = '/input/checkout';

    public const string PROMPT = '/input/prompt.md';

    public const string LOGIN = '/input/login';

    public const string DIFF_READER = '/input/read-review-diff.mjs';

    public const string ANSWER = 'answer';

    public const string LOG = 'review.log';

    private const string CLAUDE_CODE_HOST = 'api.anthropic.com';

    // The login file's slot to the probe folder's, each kept, empty, because the script reads its arguments by position.
    private const int SLOTS_BEFORE_THE_GATEWAY = 4;

    // A shell reports an end by a signal as more than this, so such a code is never the script's own.
    private const int LAST_OWN_EXIT_CODE = 128;

    private const int MEMORY_BYTES = 4 * 1024 ** 3;

    private const float CPUS = 2.0;

    // From the longest limit a job can get, because a file left behind does not tell the limit of its job.
    private const int LEFT_BEHIND_AFTER_SECONDS = JobReview::LONGEST_SECONDS + 60;

    private const string PROMPT_PREFIX = 'review-';

    private const string LOGIN_PREFIX = 'login-';

    private const string READER_PREFIX = 'reader-';

    // Beside the script, because both are the job's own files under docker/job.
    private const string READER_FILE = 'read-review-diff.mjs';

    public function __construct(
        private ReviewJobImages $images,
        private JobRunner $jobs,
        private Filesystem $filesystem,
        private ClockInterface $clock,
        private CodexAccountErrors $accountErrors,
        private AccountCooldowns $cooldowns,
        #[Autowire('%kernel.project_dir%/docker/job/review.sh')]
        private string $reviewScript,
        // Under the project folder like the jobs' output directories, because the engine mounts host paths.
        #[Autowire('%kernel.project_dir%/var/prompts')]
        private string $promptFolder,
        private ReviewProbes $probes,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @throws ReviewJobFailure|UnreadableJobAnswer
     * @throws CodexTokenExpired
     * @throws InvalidArgumentException
     * @throws JobRefused
     * @throws DockerEngineFailed
     * @throws JobEventNotRecorded
     */
    #[NoDiscard]
    public function run(#[SensitiveParameter] ReviewJobRequest $request): ReviewJobAnswer
    {
        $gateway = $this->gatewayLoginOf($request);
        $egress = $this->egressOf($request->model->provider, $gateway);
        $image = $this->images->imageFor($request->project);
        $checkout = new JobInput($this->folder($request->checkout), self::CHECKOUT);
        $this->removeInputsLeftBehind();
        $prompt = $this->inputFile(self::PROMPT_PREFIX, '.md', $request->prompt);
        $login = null;
        $reader = null;
        $probes = ProbeFolder::none();

        try {
            $login = $this->mountsTheLogin($request) ? $this->inputFile(self::LOGIN_PREFIX, '', (string) $request->login?->token()) : null;
            $reader = $this->readerFor($request);
            $probes = $this->probeFolderFor($request);
            $inputs = [$checkout, new JobInput($prompt->getPathname(), self::PROMPT), ...$this->optionalInputs($login, $reader), ...$probes->inputs()];
            $spec = new JobSpec($this->idOf($request), $image, $this->commandFor($request, $probes, $gateway), $inputs, new JobLimits(self::MEMORY_BYTES, self::CPUS, $request->seconds), $egress, heldLogin: $request->heldLogin());
            $startedAt = $this->clock->now();
            $result = $this->ranJob($request, $spec, $probes->watcher($this->probes->forTheJobLogin($request->loginRedaction()), $startedAt->modify(sprintf('+%d seconds', $request->seconds)), $this->clock));

            return $this->answerOf($request, $result, $startedAt);
        } finally {
            $this->removeInputs([...array_map(static fn (SplFileObject $file): string => $file->getPathname(), array_values(array_filter([$prompt, $login, $reader]))), ...$probes->paths()]);
        }
    }

    // After the run with the refreshed login expired too, because a token the backend expires right after its refresh is no early expiry a refresh mends: the account is cooled down as after any account error, and the job's own failure carries it.
    public function failureAfterARepeatedExpiry(CodexTokenExpired $expired): ReviewJobFailure
    {
        return $this->accountErrorsOfAJob($expired->jobStartedAt)->cooledDownAfter($expired->login->account, $expired->errors, $expired->failure);
    }

    public function failureAfterARefusedRefresh(CodexTokenExpired $expired): ReviewJobFailure
    {
        return $this->accountErrorsOfAJob($expired->jobStartedAt)->afterARefusedRefresh($expired);
    }

    private function accountErrorsOfAJob(DateTimeImmutable $startedAt): JobAccountErrors
    {
        return new JobAccountErrors($this->accountErrors, $this->cooldowns, $this->logger, $startedAt);
    }

    // Claude Code's login stays in the job's proxy, because whatever its CLI can read, a command it starts can read too; the gateway there speaks to that vendor alone, so Codex has none.
    private function gatewayLoginOf(#[SensitiveParameter] ReviewJobRequest $request): ?EgressLogin
    {
        return Provider::ClaudeCode === $request->login?->account->provider ? new EgressLogin(self::CLAUDE_CODE_HOST, $request->login->token()) : null;
    }

    // The vendor's host alone, because the review image installs nothing and the CLI talks to no other host.
    private function egressOf(Provider $provider, ?EgressLogin $login): JobEgress
    {
        $egress = match ($provider) {
            Provider::ClaudeCode => JobEgress::to(new EgressHosts(self::CLAUDE_CODE_HOST)),
            Provider::Codex => JobEgress::to(new EgressHosts('chatgpt.com')),
            default => throw ReviewJobFailure::withoutCli($provider),
        };

        return $login instanceof EgressLogin ? $egress->signedInWith($login) : $egress;
    }

    private function folder(string $path): string
    {
        $absolute = realpath($path);

        if (false === $absolute || !is_dir($absolute)) {
            throw new InvalidArgumentException(sprintf('The review checkout "%s" is no folder.', $path));
        }

        return $absolute;
    }

    // Because a killed worker never reaches the finally that removes its login; past a review's time limit and only once its lock is free, so no job that runs, a longer build included, or that its engine is still starting, reads the file. A build's login too, because the next build with a login may be long in coming.
    private function removeInputsLeftBehind(): void
    {
        // A folder that cannot be listed is left as it is, because Finder would fail the review for a cleanup that only has to happen some time.
        if (!is_dir($this->promptFolder) || !is_readable($this->promptFolder)) {
            return;
        }
        try {
            $leftBehind = new Finder()->files()->in($this->promptFolder)->depth('== 0')->name([self::LOGIN_PREFIX.'*', self::PROMPT_PREFIX.'*', self::READER_PREFIX.'*', ProbeFolder::PREFIX.'*', BuildLoginFiles::PREFIX.'*'])->filter($this->isFree(...))->date('before '.$this->clock->now()->modify(sprintf('-%d seconds', self::LEFT_BEHIND_AFTER_SECONDS))->format(DateTimeInterface::ATOM));
            $this->filesystem->remove(ProbeFolder::withFoldersOf(array_keys(iterator_to_array($leftBehind))));
        } catch (IOException|AccessDeniedException) {
            // Ignored, because another worker may be removing the same file, and a file that stays is tried again before the next review.
        }
    }

    // A file that cannot be opened counts as in use, because only a lock that was got proves that its owner is gone, so @ hides no reason that matters; the handle is closed after the check, which lets the lock go before the file is removed.
    private function isFree(SplFileInfo $file): bool
    {
        $handle = @fopen($file->getPathname(), 'r');
        if (false === $handle) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);

        return $free;
    }

    // A file of its own for each run, readable by the orchestrator's user only, so two reviews never share one; the login is a file too, because a command line is shown in process lists and messages. Locked until it is let go, because a lock dies with its process and so tells a file in use from one a killed worker left.
    private function inputFile(string $prefix, string $suffix, #[SensitiveParameter] string $content): SplFileObject
    {
        $this->filesystem->mkdir($this->promptFolder, 0o700);
        $file = $this->filesystem->tempnam($this->promptFolder, $prefix, $suffix);
        $held = new SplFileObject($file);
        if (!$held->flock(LOCK_EX)) {
            throw $this->notWritten($file, 'The input file cannot be locked.');
        }

        // A failed write throws a new exception without the write's own, because a trace of that one holds the content.
        try {
            $this->filesystem->appendToFile($file, $content);
        } catch (IOException $failed) {
            throw $this->notWritten($file, $failed->getMessage());
        }

        return $held;
    }

    private function notWritten(string $file, string $reason): IOException
    {
        try {
            $this->filesystem->remove($file);
        } catch (IOException) {
            // Ignored, because the failed write is the cause to report, and the file is tried again before the next review.
        }

        return new IOException($reason, path: $file);
    }

    private function mountsTheLogin(#[SensitiveParameter] ReviewJobRequest $request): bool
    {
        return Provider::Codex === $request->login?->account->provider;
    }

    // A copy under the prompt folder, never the project's own file, because the engine resolves a mount's source on its own host, where only the folders the manual lists are at the same path.
    private function readerFor(#[SensitiveParameter] ReviewJobRequest $request): ?SplFileObject
    {
        if (!$this->readsTheDiffWithTheReader($request)) {
            return null;
        }

        return $this->inputFile(self::READER_PREFIX, '.mjs', $this->filesystem->readFile(dirname($this->reviewScript).'/'.self::READER_FILE));
    }

    // Codex alone, because its file tools are off; Claude Code reads the diff file with its own Read tool.
    private function readsTheDiffWithTheReader(#[SensitiveParameter] ReviewJobRequest $request): bool
    {
        return Provider::Codex === $request->model->provider && null !== $request->diffFile;
    }

    private function probeFolderFor(#[SensitiveParameter] ReviewJobRequest $request): ProbeFolder
    {
        return ProbeFolder::for($request->probes, fn (): SplFileObject => $this->inputFile(ProbeFolder::PREFIX, '', ProbeFolder::HELD), dirname($this->reviewScript).'/'.ProbeFolder::TOOL_FILE);
    }

    /**
     * @return list<JobInput>
     */
    private function optionalInputs(?SplFileObject $login, ?SplFileObject $reader): array
    {
        return [
            ...($login instanceof SplFileObject ? [new JobInput($login->getPathname(), self::LOGIN)] : []),
            ...($reader instanceof SplFileObject ? [new JobInput($reader->getPathname(), self::DIFF_READER)] : []),
        ];
    }

    // Length-prefixed, so no project, head and reviewer names another's job; one id each, so the runner refuses a second run of the same reviewer on the same head while one runs.
    private function idOf(#[SensitiveParameter] ReviewJobRequest $request): JobId
    {
        $parts = [$request->project, $request->head, $request->reviewer, $request->model->provider->value];
        $key = implode('', array_map(static fn (string $part): string => strlen($part).':'.$part, $parts));

        return new JobId('review-'.substr(hash('sha256', $key), 0, 40));
    }

    // The gateway and its pass on the command line, which every command of the job may read, because they are worth nothing outside this one job.
    private function commandFor(#[SensitiveParameter] ReviewJobRequest $request, ProbeFolder $probes, ?EgressLogin $gateway): JobCommand
    {
        $last = $probes->lastArguments($this->lastArgumentsOf($request));
        if ($gateway instanceof EgressLogin) {
            $last = [...array_pad($last, self::SLOTS_BEFORE_THE_GATEWAY, ''), EgressLogin::GATEWAY, $gateway->pass];
        }

        return new JobCommand('/bin/sh', '-c', $this->filesystem->readFile($this->reviewScript), 'intakt-review', self::CHECKOUT, $request->head, self::PROMPT, $request->model->provider->value, $request->model->model, ...$last);
    }

    // The login slot stays, empty, in front of a diff file name, because the script reads its arguments by position; the reader follows the name.
    /**
     * @return list<string>
     */
    private function lastArgumentsOf(#[SensitiveParameter] ReviewJobRequest $request): array
    {
        $login = $this->mountsTheLogin($request) ? self::LOGIN : '';

        return match (true) {
            $this->readsTheDiffWithTheReader($request) => [$login, (string) $request->diffFile, self::DIFF_READER],
            null !== $request->diffFile => [$login, $request->diffFile],
            '' !== $login => [$login],
            default => [],
        };
    }

    // The spec is sensitive too, because its egress and its command line hold the gateway's pass, which a trace with arguments would show.
    private function ranJob(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobSpec $spec, ?JobWatcher $watcher): ?JobResult
    {
        try {
            return $this->jobs->run($spec, $watcher);
        } catch (JobOutputRefused) {
            // No result, because the job wrote what the runner refuses to read.
            return null;
        } catch (DockerEngineFailed $failed) {
            throw $this->loggedWithoutTheLogin($request, $spec, $failed);
        }
    }

    // Here, because only the job knows its login and its gateway's pass, and the usage row and the round's row are both written from what it throws; every other secret shape too, because the engine's words end up in the ledger, which no publication redacts later.
    private function loggedWithoutTheLogin(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobSpec $spec, #[SensitiveParameter] DockerEngineFailed $failed): DockerEngineFailed
    {
        $reasons = array_map(static fn (string $message): string => new Redaction()->redact($request->withoutLogin($message), (string) $spec->egress->login?->pass), $this->engineMessagesOf($failed));
        $keySafe = $failed->withKeySafeReason(implode(' Then: ', $reasons));
        new ReviewJobWarnings($this->logger)->ofAFailedEngine($request, $keySafe);

        return $keySafe;
    }

    // The first failure first, because a container the engine then refuses to remove replaces it with that refusal and keeps it only as the previous one; another class is left out, because nobody vouches for its words.
    /**
     * @return non-empty-list<string>
     */
    private function engineMessagesOf(#[SensitiveParameter] DockerEngineFailed $failed): array
    {
        $messages = [$failed->getMessage()];
        for ($earlier = $failed->getPrevious(); $earlier instanceof Throwable; $earlier = $earlier->getPrevious()) {
            if ($earlier instanceof DockerEngineFailed) {
                array_unshift($messages, $earlier->getMessage());
            }
        }

        return $messages;
    }

    private function answerOf(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] ?JobResult $result, DateTimeImmutable $startedAt): ReviewJobAnswer
    {
        if (!$result instanceof JobResult) {
            throw ReviewJobFailure::withoutResult();
        }

        try {
            return match ($result->end->cause) {
                JobCause::MemoryKilled => throw ReviewJobFailure::outOfMemory($this->usageIn($request, $result->output), $this->stageOf($request, $result->output)),
                JobCause::TimedOut => throw ReviewJobFailure::outOfTime($this->usageIn($request, $result->output), $this->stageOf($request, $result->output)),
                JobCause::Exited => 0 === $result->end->exitCode ? $this->answered($request, $result->output) : throw $this->endedWith($request, $result->output, $result->end->exitCode),
            };
        } catch (ReviewJobFailure|UnreadableJobAnswer $failure) {
            new ReviewJobWarnings($this->logger)->ofAClaudeCodeError($request, $result->output, $failure);

            throw $this->accountErrorsOfAJob($startedAt)->after($request, $result, $failure);
        }
    }

    /**
     * @return list<TokenUsageInterface>
     */
    private function usageIn(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobOutput $output): array
    {
        return ReviewJobAnswer::usageIn($request->model->provider, $output->contents(self::ANSWER) ?? '', $request->withoutLogin(...));
    }

    // Before the CLI only with a log and no sign of the CLI; any doubt, a missing log too, counts as after, because that leaves the call unsettled instead of settling a paid call as free.
    private function stageOf(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobOutput $output): ReviewJobStage
    {
        $before = null !== $output->contents(self::LOG) && !$this->showsTheCli($request, $output);

        return $before ? ReviewJobStage::BeforeTheCli : ReviewJobStage::AfterTheCli;
    }

    // The script's start or exit line, or anything in the answer, because only the CLI writes to it and the script removes it when the CLI does not run; either may be lost without the other. Read before the redaction, because a login that is part of the line would hide it.
    private function showsTheCli(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobOutput $output): bool
    {
        return '' !== ($output->contents(self::ANSWER) ?? '') || [] !== $this->linesIn($output->contents(self::LOG) ?? '', preg_quote($request->model->provider->value, '/').' (started|exited with \d+)');
    }

    private function answered(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobOutput $output): ReviewJobAnswer
    {
        $provider = $request->model->provider;
        $status = $this->cliStatusIn($request, $output) ?? throw ReviewJobFailure::withoutCliExit($provider, $this->usageIn($request, $output));

        if (0 !== $status) {
            throw ReviewJobFailure::cliFailed($provider, $status, $this->usageIn($request, $output));
        }

        return ReviewJobAnswer::read($provider, $output->contents(self::ANSWER) ?? '', $request->withoutLogin(...));
    }

    // The CLI cannot set the script's exit code, which is not 0 only before the CLI ran or when the log could not be written; with a sign of the CLI, it ran. Without a log, a signal may have ended a job that had one, and any other code is the script's own or that of the start check before it.
    private function endedWith(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobOutput $output, int $exitCode): ReviewJobFailure
    {
        $neverLogged = null === $output->contents(self::LOG) && $exitCode <= self::LAST_OWN_EXIT_CODE && !$this->showsTheCli($request, $output);

        return match ($neverLogged ? ReviewJobStage::BeforeTheCli : $this->stageOf($request, $output)) {
            ReviewJobStage::AfterTheCli => ReviewJobFailure::ended($request->model->provider, $exitCode, $this->usageIn($request, $output)),
            ReviewJobStage::BeforeTheCli => ReviewJobFailure::refused($this->refusalIn($request, $output) ?? sprintf('it exited with %d', $exitCode)),
        };
    }

    // The script refuses before the CLI runs, so the log holds only its own lines and git's.
    private function refusalIn(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobOutput $output): ?string
    {
        return array_last($this->linesIn($request->withoutLogin($output->contents(self::LOG) ?? ''), 'refused: (.*)'));
    }

    // The last such line, because the script writes it after the CLI ended, and the CLI's own errors in the log come before it.
    private function cliStatusIn(#[SensitiveParameter] ReviewJobRequest $request, #[SensitiveParameter] JobOutput $output): ?int
    {
        $status = array_last($this->linesIn($output->contents(self::LOG) ?? '', preg_quote($request->model->provider->value, '/').' exited with (\d+)'));

        return null === $status ? null : (int) $status;
    }

    // Whole lines only, with their line end, because a write that failed leaves part of a line, which says nothing.
    /**
     * @return list<string>
     */
    private function linesIn(#[SensitiveParameter] string $log, string $pattern): array
    {
        preg_match_all('/^'.$pattern.'\n/m', $log, $lines);

        return $lines[1];
    }

    // A failed removal is ignored, because an exception thrown here would replace the job's answer or its failure, and with it the usage the job reported; the next review's sweep removes what stays.
    /**
     * @param list<string> $paths
     */
    private function removeInputs(array $paths): void
    {
        try {
            $this->filesystem->remove($paths);
        } catch (IOException) {
            // Left to removeInputsLeftBehind(), because it removes a review's inputs once the job's time limit has passed.
        }
    }
}
