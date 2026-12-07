<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Closure;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Plugin\LocalGitForge\UseCase\BootHead\BootStep;
use Override;

// No container engine: records each job and what its two inputs held while it ran, because the caller removes both afterwards.
final class RecordingBootJobs implements JobRunner
{
    /** @var list<JobSpec> */
    public array $specs = [];

    /** @var list<string> */
    public array $harnesses = [];

    /** @var list<bool> */
    public array $snapshotHadComposerJson = [];

    /**
     * @param Closure(JobSpec): JobResult $answer
     */
    public function __construct(private readonly Closure $answer)
    {
    }

    /**
     * @param array<string, string> $files
     */
    public static function answering(array $files, JobCause $cause = JobCause::Exited, int $exitCode = 0): self
    {
        return new self(static fn (): JobResult => self::resultOf($files, $cause, $exitCode));
    }

    /**
     * @param array<string, string> $files
     */
    public static function reaching(BootStep $step, array $files = []): self
    {
        return self::answering($files, JobCause::Exited, $step->value);
    }

    public static function booted(string $statusLine, int $exit = 0): self
    {
        return self::reaching(0 === $exit ? BootStep::HarnessExitedZero : BootStep::HarnessExitedNonZero, ['boot-status' => $statusLine."\n"]);
    }

    /**
     * @param array<string, string> $files
     */
    public static function resultOf(array $files, JobCause $cause = JobCause::Exited, int $exitCode = 0): JobResult
    {
        $output = [];

        foreach ($files as $name => $contents) {
            $output[] = new JobOutputFile($name, $contents);
        }

        return new JobResult(new JobEnd($cause, $exitCode), new JobOutput(...$output));
    }

    #[Override]
    public function run(JobSpec $spec, ?JobWatcher $watcher = null): JobResult
    {
        $this->specs[] = $spec;
        $this->snapshotHadComposerJson[] = is_file($spec->inputs[0]->hostPath.'/composer.json');
        $this->harnesses[] = (string) file_get_contents($spec->inputs[1]->hostPath);

        return ($this->answer)($spec);
    }
}
