<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Closure;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

// The steps of a probe run: a throwaway export of a commit with a scratch home, its composer install in the sandbox and its processes, so what runs there never writes into the repository or the install's home.
final readonly class CommitSnapshots
{
    // Plugins stay on, because symfony/runtime writes vendor/autoload_runtime.php as one; a plugin is the commit's code like the code bin/instance boots. Standard output goes to /dev/null inside the sandbox, because an install's log can run to megabytes that the worker would only drop; exec keeps composer's own exit code, and a composer the shell cannot find or run exits 127 or 126.
    private const array INSTALL = ['sh', '-c', 'exec "$@" >/dev/null', 'sh', 'composer', 'install', '--no-interaction', '--no-progress', '--no-scripts'];
    // The shell's codes for a command it cannot execute (126) or cannot find (127), because a missing or broken composer is the step's fault, never the commit's.
    private const array COULD_NOT_RUN = [126, 127];
    // The most a step's pipe is read at once, because Process reads a pipe that keeps delivering full chunks into one string before it calls a listener, so a step that writes fast would grow the worker's memory by everything it writes; finished() reads each pipe one chunk at a time instead.
    private const int CHUNK_BYTES = 8192;

    // A step's own exit code when the kernel ended it with a signal, as a shell reports it.
    private const int SIGNALLED = 128;

    private const int KILL = 9;

    // How long finished() waits between looks at a step that closed its pipes but has not ended.
    private const int EXIT_POLL_MICROSECONDS = 10_000;

    // An allowlist, so neither the install nor the commit's code gets a token of the booting install from its environment (COMPOSER_AUTH); HOME and COMPOSER_HOME are left out too, because Composer loads the install's auth.json from COMPOSER_HOME or from under HOME and a plugin of the commit reads those tokens through Composer's config, so both processes get a scratch home instead; COMPOSER_CACHE_DIR stays, so the package cache is shared when the install sets one (read-only in the probe sandbox).
    private const array INHERITED_VARIABLES = [
        'PATH', 'LANG', 'LC_ALL', 'LC_CTYPE', 'TZ', 'TMPDIR', 'COMPOSER_CACHE_DIR',
        'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy',
    ];

    private const string SCRATCH_HOME_SUFFIX = '-home';

    // The path a shell uses when none is set, for a PATH that is unset or keeps no absolute entry, because Process's own lookup fell back to the system's default before the lookup moved here.
    private const string DEFAULT_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    public function forgeFor(ChangeSource $source): LocalGitForge
    {
        return new LocalGitForge(LocalRepository::existingAt($source->repository, $source->base), new NameStatusParser());
    }

    // One empty home beside an export of the commit, which has no .git, removed with it, so what Composer or the commit's code writes there (an auth.json, a config) reaches neither the install's home nor the next run, and the step has no way back into the repository.
    /**
     * @template T
     *
     * @param Closure(string): T $work
     *
     * @return T
     */
    public function withExportOf(LocalGitForge $forge, CommitId $commit, Closure $work): mixed
    {
        return $forge->withExportOf($commit, function (string $export) use ($work): mixed {
            $home = $this->homeOf($export);
            $this->createdEmpty($home);

            try {
                return $work($export);
            } finally {
                new Filesystem()->remove($home);
            }
        });
    }

    /**
     * @param list<string> $hidden
     */
    public function sandboxOf(string $snapshot, array $hidden): ProbeSandbox
    {
        return new ProbeSandbox($snapshot, $this->homeOf($snapshot), $hidden);
    }

    // A sandbox that could not start, or did not become ready within the limit, is a composer that could not run, because that is the step's fault and never the commit's. Its standard error is kept as a tail of $keptBytes while it arrives and its standard output never reaches this process (INSTALL), because an install's log can run to megabytes.
    public function installIn(ProbeSandbox $sandbox, int $seconds, int $keptBytes): ComposerInstall
    {
        $errors = new SandboxErrors($keptBytes);
        $install = $this->finished($this->stepIn($sandbox, self::INSTALL, $seconds), $errors);

        if (!$errors->started()) {
            return new ComposerInstall(InstallEnd::CouldNotRun, null !== $install
                ? 'the probe sandbox could not start: '.$errors->output()
                : sprintf('the probe sandbox did not become ready within %d seconds.', $seconds));
        }

        return $this->installEnd($install, $errors);
    }

    // The install's step, with the network, because the install fetches the commit's packages; not started yet, so the caller can hand finished() the errors that read its ready line.
    /**
     * @param list<string> $command
     */
    public function stepIn(ProbeSandbox $sandbox, array $command, int $seconds): SandboxStep
    {
        return $this->stepOf($sandbox->around($command), $sandbox->snapshot, $seconds);
    }

    // Not started yet, so the caller can hand finished() a listener for the step's output and the errors that read its ready line. On a limit the sandbox's first process is killed at once, which takes its PID namespace and so every process the step started down with it.
    /**
     * @param list<string> $command
     */
    public function offlineStepIn(ProbeSandbox $sandbox, array $command, int $seconds): SandboxStep
    {
        return $this->stepOf($sandbox->offlineAround($command), $sandbox->snapshot, $seconds);
    }

    // The step's exit code, or null when it passed its limit: a commit's own process that does is the commit's failure, so a commit that hangs cannot switch a check off with a crash; on the limit the sandbox's first process is killed at once. Each pipe is read at most one chunk at a time, so neither stream is ever held whole: standard output goes to the listener chunk by chunk, or is dropped without one, and standard error goes to the sandbox's errors chunk by chunk.
    /**
     * @param (Closure(string): void)|null $onOutput
     */
    public function finished(SandboxStep $step, SandboxErrors $errors, ?Closure $onOutput = null): ?int
    {
        $deadline = hrtime(true) + $step->seconds * 1_000_000_000;
        $process = proc_open($step->command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $step->directory, $step->environment);

        if (!is_resource($process)) {
            throw new RuntimeException(sprintf('The probe step %s could not be started.', $step->command[0]));
        }

        $open = [1 => $pipes[1], 2 => $pipes[2]];

        foreach ($open as $pipe) {
            stream_set_blocking($pipe, false);
        }

        while ([] !== $open) {
            $read = array_values($open);

            if (!$this->readable($read, $deadline)) {
                return $this->killed($process, $open);
            }

            foreach ($read as $pipe) {
                $chunk = (string) fread($pipe, self::CHUNK_BYTES);
                $stream = array_search($pipe, $open, true);

                if ('' === $chunk && feof($pipe)) {
                    fclose($pipe);
                    unset($open[$stream]);
                } elseif (1 === $stream && $onOutput instanceof Closure) {
                    $onOutput($chunk);
                } elseif (2 === $stream && '' !== $chunk) {
                    $errors->add($chunk);
                }
            }
        }

        return $this->exitCodeOf($process, $deadline);
    }

    // Every part of the folder's path is checked, because a link at any of them (a tests that is a link, not only a tests/Probe) would make writing a file there change a file outside the snapshot.
    public function hasPlainFolder(string $snapshot, string $folder): bool
    {
        $path = $snapshot;

        foreach (explode('/', $folder) as $part) {
            $path .= '/'.$part;

            if (is_link($path) || (file_exists($path) && !is_dir($path))) {
                return false;
            }
        }

        return true;
    }

    // Removed before it is written, because the commit's own file of that name may be a link, which writing would follow.
    public function place(string $snapshot, string $path, string $content): void
    {
        $filesystem = new Filesystem();
        $filesystem->remove($snapshot.'/'.$path);
        $filesystem->dumpFile($snapshot.'/'.$path, $content);
    }

    // With mkdir() itself, which refuses a name that exists, a link among them, because a folder or link planted at the home's name beside the export would otherwise become the home and take Composer's writes; checked after, so only a plain folder this process made is used.
    private function createdEmpty(string $home): void
    {
        if (!@mkdir($home, 0o700) || is_link($home) || !is_dir($home)) {
            throw new RuntimeException(sprintf('The probe step\'s scratch home %s could not be created as a new folder.', $home));
        }
    }

    /**
     * @param list<resource> $read
     */
    private function readable(array &$read, int $deadline): bool
    {
        $left = intdiv(max(0, $deadline - hrtime(true)), 1000);

        if (0 === $left) {
            return false;
        }

        $write = null;
        $except = null;

        return false !== @stream_select($read, $write, $except, intdiv($left, 1_000_000), $left % 1_000_000) || $deadline > hrtime(true);
    }

    // After the pipes closed, because a step can close them and go on running; its limit still holds.
    /**
     * @param resource $process
     */
    private function exitCodeOf($process, int $deadline): ?int
    {
        while (($status = proc_get_status($process))['running']) {
            if (hrtime(true) >= $deadline) {
                return $this->killed($process, []);
            }

            usleep(self::EXIT_POLL_MICROSECONDS);
        }

        proc_close($process);

        return $status['signaled'] ? self::SIGNALLED + $status['termsig'] : $status['exitcode'];
    }

    /**
     * @param resource            $process
     * @param array<int, resource> $open
     */
    private function killed($process, array $open): null
    {
        proc_terminate($process, self::KILL);
        array_map(fclose(...), $open);
        proc_close($process);

        return null;
    }

    /**
     * @param list<string> $command
     */
    private function stepOf(array $command, string $snapshot, int $seconds): SandboxStep
    {
        return new SandboxStep([$this->resolved($command[0]), ...array_slice($command, 1)], $snapshot, $this->environment($this->homeOf($snapshot)), $seconds);
    }

    private function installEnd(?int $exitCode, SandboxErrors $errors): ComposerInstall
    {
        return match (true) {
            null === $exitCode => new ComposerInstall(InstallEnd::TimedOut, ''),
            in_array($exitCode, self::COULD_NOT_RUN, true) => new ComposerInstall(InstallEnd::CouldNotRun, $errors->output()),
            0 !== $exitCode => new ComposerInstall(InstallEnd::Failed, $errors->output()),
            default => new ComposerInstall(InstallEnd::Installed, ''),
        };
    }

    // Looked up in the absolute entries of PATH here, because proc_open looks a bare name up in this process's own PATH, where an empty or relative entry would find the commit's file in the snapshot it starts in.
    private function resolved(string $program): string
    {
        if (str_contains($program, '/')) {
            return $program;
        }

        foreach (explode(':', $this->absoluteEntriesOf((string) getenv('PATH'))) as $entry) {
            if ('' !== $entry && is_file($entry.'/'.$program) && is_executable($entry.'/'.$program)) {
                return $entry.'/'.$program;
            }
        }

        // A path that cannot exist, so a program missing from every absolute entry cannot run (127) rather than be found by proc_open's own lookup.
        return '/nonexistent/'.$program;
    }

    private function homeOf(string $snapshot): string
    {
        return $snapshot.self::SCRATCH_HOME_SUFFIX;
    }

    // The whole environment of the step: proc_open() passes nothing else, so no variable of this process reaches the step unless it is named here.
    /**
     * @return array<string, string>
     */
    private function environment(string $home): array
    {
        $environment = [];

        foreach (self::INHERITED_VARIABLES as $name) {
            $value = getenv($name);

            if (false !== $value) {
                $environment[$name] = $value;
            }
        }

        return [...$environment, 'PATH' => $this->absoluteEntriesOf((string) getenv('PATH')), 'HOME' => $home, 'COMPOSER_HOME' => $home];
    }

    // Only absolute entries, because the process starts in the snapshot, where an empty or relative entry would run a file of the commit named unshare, sh or composer before the sandbox; the default path when none is left.
    private function absoluteEntriesOf(string $path): string
    {
        $entries = implode(':', array_filter(explode(':', $path), static fn (string $entry): bool => str_starts_with($entry, '/')));

        return '' === $entries ? self::DEFAULT_PATH : $entries;
    }
}
