<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Runs the build job's own command on this machine with a scripted `claude` first on its path, so it needs no container engine.
final readonly class ScriptedCliJobRunner implements JobRunner
{
    public function __construct(
        private ScriptedJobRunner $scripted,
        // A folder with an executable `claude`; it keeps what the job was given, because the caller removes its inputs once the job ended.
        #[Autowire('%env(BUILD_JOB_CLI)%')]
        private string $cli,
    ) {
    }

    public function run(JobSpec $spec, ?JobWatcher $watcher = null): JobResult
    {
        if ('' === $this->cli) {
            return $this->scripted->run($spec, $watcher);
        }

        // Because the path splits at a colon and is read from the work folder, and an installed CLI on it runs outside any container.
        if (!str_starts_with($this->cli, '/') || str_contains($this->cli, ':') || !is_file($this->cli.'/claude') || !is_executable($this->cli.'/claude')) {
            throw new LogicException('BUILD_JOB_CLI is no absolute folder, free of colons, with an executable claude.');
        }

        $files = new Filesystem();
        $files->remove([$this->cli.'/work', $this->cli.'/output', $this->cli.'/received']);
        $files->mkdir([$this->cli.'/work', $this->cli.'/output', $this->cli.'/received']);
        $this->keep($spec, $files);
        $script = new Process($this->onThisMachine($spec), $this->cli.'/work', $this->environment(), timeout: 120);

        return new JobResult(new JobEnd(JobCause::Exited, $script->run()), new JobOutputDirectories($this->cli)->read($this->cli.'/output'));
    }

    private function keep(JobSpec $spec, Filesystem $files): void
    {
        // Without the script's text, because it would hide the arguments that matter.
        $given = ['arguments' => array_slice([...$spec->command], 3), 'inputs' => array_map(static fn (JobInput $input): string => $input->containerPath, $spec->inputs)];
        $files->dumpFile($this->cli.'/job.json', json_encode($given, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        foreach ($spec->inputs as $input) {
            if (is_file($input->hostPath)) {
                $files->copy($input->hostPath, $this->cli.'/received/'.basename($input->containerPath));
            }
        }
    }

    // Each argument that names a mounted input names its host path here, because nothing is mounted.
    /**
     * @return list<string>
     */
    private function onThisMachine(JobSpec $spec): array
    {
        $hostPaths = array_column(array_map(static fn (JobInput $input): array => [$input->containerPath, $input->hostPath], $spec->inputs), 1, 0);

        return array_map(static fn (string $argument): string => $hostPaths[$argument] ?? $argument, [...$spec->command]);
    }

    // Only what a job container sets, because any other variable would pass for one the job was given.
    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        return [
            ...array_fill_keys(array_filter(array_keys([...getenv(), ...$_ENV, ...$_SERVER]), is_string(...)), false),
            'HOME' => $this->cli.'/work',
            'TMPDIR' => $this->cli.'/work',
            'INTAKT_JOB_OUTPUT' => $this->cli.'/output',
            'PATH' => $this->cli.':'.getenv('PATH'),
        ];
    }
}
