<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Job\Infrastructure\EgressLog;
use Intakt\Core\Job\Infrastructure\EgressProxyDefinition;
use Intakt\Core\Job\Infrastructure\EgressRoute;
use Intakt\Core\Job\Infrastructure\JobContainerDefinition;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use Intakt\Tests\Core\Job\LocalEgressProxy;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Runs the build job's own command on this machine with a scripted `claude` or `codex` first on its path, and the job's own proxy beside it, so it needs no container engine; it looks at the running job's output as ContainerJobRunner does.
final readonly class ScriptedCliJobRunner implements JobRunner
{
    private const string PROXY_IN_THE_JOB = 'http://egress-proxy:3128';
    private const string GATEWAY_IN_THE_JOB = 'http://egress-proxy:3129';
    private const int NANOSECONDS_BETWEEN_LOOKS = 500_000_000;

    public function __construct(
        private ScriptedJobRunner $scripted,
        // Keeps what the job was given, because the caller removes its inputs once the job ended.
        #[Autowire('%env(BUILD_JOB_CLI)%')]
        private string $cli,
    ) {
    }

    public function run(JobSpec $spec, ?JobWatcher $watcher = null): JobResult
    {
        if ('' === $this->cli) {
            return $this->scripted->run($spec, $watcher);
        }

        // Read from the last argument, because the script is told which CLI to start there and nothing for Claude Code.
        $name = Provider::Codex->value === array_last([...$spec->command]) ? 'codex' : 'claude';
        $script = $this->cli.'/'.$name;

        // Because the path search passes over a CLI it cannot name or start, and an installed one runs outside any container.
        if (!str_starts_with($script, '/') || str_contains($script, ':') || !is_file($script) || !is_executable($script) || !str_starts_with((string) file_get_contents($script), "#!/bin/sh\n")) {
            throw new LogicException(sprintf('BUILD_JOB_CLI names no usable %s.', $name));
        }

        $files = new Filesystem();
        $files->remove([$this->cli.'/work', $this->cli.'/output', $this->cli.'/received', $this->cli.'/proxy']);
        $files->mkdir([$this->cli.'/work', $this->cli.'/output', $this->cli.'/received']);
        $this->keep($spec, $files);
        $proxy = LocalEgressProxy::start($this->cli.'/proxy', $this->proxyEnvironment($spec));

        try {
            $script = new Process($this->onThisMachine($spec, $proxy), $this->cli.'/work', $this->environment(), timeout: 120);
            $script->start();
            $this->watch($script, $spec, $watcher);
            $ended = new JobEnd(JobCause::Exited, $script->wait());
            $files->dumpFile($this->cli.'/vendor-requests', implode("\n", $proxy->requests()));
            $files->dumpFile($this->cli.'/proxy-output', $proxy->output());
            $log = $proxy->standardOutput();
        } finally {
            $proxy->stop();
        }

        return new JobResult(
            $ended,
            new JobOutputDirectories($this->cli)->read($this->cli.'/output', $spec->optionalOutput),
            vendorLimit: new EgressLog()->limitIn($log),
            loginRejected: new EgressLog()->rejectsTheLoginIn($log),
        );
    }

    private function keep(JobSpec $spec, Filesystem $files): void
    {
        // Without the script's text, because it would hide the arguments that matter.
        $given = ['arguments' => array_slice([...$spec->command], 3), 'inputs' => array_map(static fn (JobInput $input): string => $input->containerPath, $spec->inputs)];
        $files->dumpFile($this->cli.'/job.json', json_encode($given, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        // What the engine would be asked for, the script's text included.
        $container = new JobContainerDefinition(dirname(__DIR__, 3).'/docker/job/start-check.sh')->of($spec, '/output', EgressRoute::through('intakt-job', self::PROXY_IN_THE_JOB))->definition;
        $files->dumpFile($this->cli.'/container.json', json_encode($container, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        foreach ($spec->inputs as $input) {
            $kept = $this->cli.'/received/'.basename($input->containerPath);
            is_file($input->hostPath) ? $files->copy($input->hostPath, $kept) : $files->mirror($input->hostPath, $kept);
        }
    }

    /**
     * @return array<string, string>
     */
    private function proxyEnvironment(JobSpec $spec): array
    {
        $variables = new EgressProxyDefinition()->of($spec, 'intakt-job', 'intakt-egress-proxy')['Env'];
        $environment = [];

        foreach (is_array($variables) ? $variables : [] as $variable) {
            [$name, $value] = explode('=', is_string($variable) ? $variable : '', 2) + ['', ''];
            $environment[$name] = $value;
        }

        return $environment;
    }

    // A mounted input's path becomes its host path and the gateway its local address, because nothing is mounted and no container has a name here; the progress report comes every second, because a test would otherwise wait ten for the first one that shows a step.
    /**
     * @return list<string>
     */
    private function onThisMachine(JobSpec $spec, LocalEgressProxy $proxy): array
    {
        $local = array_column(array_map(static fn (JobInput $input): array => [$input->containerPath, $input->hostPath], $spec->inputs), 1, 0);

        return array_map(static fn (string $argument): string => self::GATEWAY_IN_THE_JOB === $argument ? $proxy->address() : $local[$argument] ?? str_replace("\n            sleep 10\n        done\n", "\n            sleep 1\n        done\n", $argument), [...$spec->command]);
    }

    // Only what a job container sets, because any other variable would pass for one the job was given; its proxy is a closed port, so only a request that goes past it to the gateway arrives.
    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        return [
            ...array_fill_keys(array_filter(array_keys([...getenv(), ...$_ENV, ...$_SERVER]), is_string(...)), false),
            ...array_fill_keys(['HTTP_PROXY', 'HTTPS_PROXY', 'http_proxy', 'https_proxy'], 'http://127.0.0.1:9'),
            'HOME' => $this->cli.'/work',
            'TMPDIR' => $this->cli.'/work',
            'INTAKT_JOB_OUTPUT' => $this->cli.'/output',
            'PATH' => $this->cli.':'.getenv('PATH'),
        ];
    }

    // Ends with the first signal, because the script then ends by itself and one stop is all a test needs.
    private function watch(Process $script, JobSpec $spec, ?JobWatcher $watcher): void
    {
        $lookedAt = hrtime(true);

        while ($script->isRunning()) {
            $script->checkTimeout();
            usleep(20_000);

            if (!$watcher instanceof JobWatcher || hrtime(true) - $lookedAt < self::NANOSECONDS_BETWEEN_LOOKS) {
                continue;
            }

            $lookedAt = hrtime(true);

            if ($this->asks($watcher, $spec)) {
                $script->signal(SIGUSR1);
                $watcher->signalled();

                return;
            }
        }
    }

    private function asks(JobWatcher $watcher, JobSpec $spec): bool
    {
        try {
            $soFar = new JobOutputDirectories($this->cli)->read($this->cli.'/output', $spec->optionalOutput);
        } catch (JobOutputRefused) {
            return $watcher->shouldWindDownSeeingNothing();
        }

        return $watcher->shouldWindDown($soFar);
    }
}
