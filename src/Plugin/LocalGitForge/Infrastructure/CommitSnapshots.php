<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Closure;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

// The steps of a probe run: a throwaway export of a commit with a scratch home, its composer install in the sandbox and its processes, so what runs there never writes into the repository or the install's home.
final readonly class CommitSnapshots
{
    // Plugins stay on, because symfony/runtime writes vendor/autoload_runtime.php as one; a plugin is the commit's code like the code bin/instance boots.
    private const array INSTALL = ['composer', 'install', '--no-interaction', '--no-progress', '--no-scripts'];
    // The shell's codes for a command it cannot execute (126) or cannot find (127), because a missing or broken composer is the step's fault, never the commit's.
    private const array COULD_NOT_RUN = [126, 127];
    // Standard output goes to /dev/null before it reaches this process, because Process reads a pipe that keeps delivering full chunks into one string before it calls the listener, so a verbose install would still grow the worker's memory by megabytes; exec keeps the sandbox's first process the one a limit kills.
    private const array WITHOUT_OUTPUT = ['sh', '-c', 'exec "$@" >/dev/null', 'sh'];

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
            $filesystem = new Filesystem();
            $filesystem->mkdir($this->homeOf($export), 0o700);

            try {
                return $work($export);
            } finally {
                $filesystem->remove($this->homeOf($export));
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

    // A sandbox that could not start, or did not become ready within the limit, is a composer that could not run, because that is the step's fault and never the commit's. Its standard error is kept as a tail of $keptBytes while it arrives and its standard output never reaches this process, because an install's log can run to megabytes.
    public function installIn(ProbeSandbox $sandbox, int $seconds, int $keptBytes): ComposerInstall
    {
        $errors = new SandboxErrors($keptBytes);
        $install = $this->finished($this->processOf([...self::WITHOUT_OUTPUT, ...$sandbox->around(self::INSTALL)], $sandbox->snapshot, $seconds), $errors);

        if (!$errors->started()) {
            return new ComposerInstall(InstallEnd::CouldNotRun, $install instanceof Process
                ? 'the probe sandbox could not start: '.$errors->output()
                : sprintf('the probe sandbox did not become ready within %d seconds.', $seconds));
        }

        return $this->installEnd($install, $errors);
    }

    // With the network, because the install fetches the commit's packages; not started yet, so the caller can hand finished() the errors that read its ready line.
    /**
     * @param list<string> $command
     */
    public function stepIn(ProbeSandbox $sandbox, array $command, int $seconds): Process
    {
        return $this->processOf($sandbox->around($command), $sandbox->snapshot, $seconds);
    }

    // Not started yet, so the caller can hand finished() a listener for the step's output and the errors that read its ready line. On a limit the sandbox's first process is killed at once, which takes its PID namespace and so every process the step started down with it.
    /**
     * @param list<string> $command
     */
    public function offlineStepIn(ProbeSandbox $sandbox, array $command, int $seconds): Process
    {
        return $this->processOf($sandbox->offlineAround($command), $sandbox->snapshot, $seconds);
    }

    // Standard output is never kept: it goes to the listener chunk by chunk, or is dropped without one, so a step that writes a lot cannot fill the worker's temp folder; standard error goes to the sandbox's errors chunk by chunk and is not kept either.
    /**
     * @param (Closure(string): void)|null $onOutput
     */
    public function finished(Process $process, SandboxErrors $errors, ?Closure $onOutput = null): ?Process
    {
        // A commit's own process that passes its limit is the commit's failure (null), so a commit that hangs cannot switch a check off with a crash.
        try {
            $process->run($this->listenerFor($process, $errors, $onOutput));
        } catch (ProcessTimedOutException) {
            return null;
        }

        return $process;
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

    /**
     * @param (Closure(string): void)|null $onOutput
     */
    private function listenerFor(Process $process, SandboxErrors $errors, ?Closure $onOutput): Closure
    {
        return static function (string $type, string $chunk) use ($process, $errors, $onOutput): void {
            if (Process::OUT === $type) {
                if ($onOutput instanceof Closure) {
                    $onOutput($chunk);
                }

                $process->clearOutput();
            } else {
                $errors->add($chunk);
                $process->clearErrorOutput();
            }
        };
    }

    /**
     * @param list<string> $command
     */
    private function processOf(array $command, string $snapshot, int $seconds): Process
    {
        return new Process([$this->resolved($command[0]), ...array_slice($command, 1)], $snapshot, $this->environment($this->homeOf($snapshot)), timeout: $seconds);
    }

    private function installEnd(?Process $install, SandboxErrors $errors): ComposerInstall
    {
        return match (true) {
            !$install instanceof Process => new ComposerInstall(InstallEnd::TimedOut, ''),
            in_array($install->getExitCode(), self::COULD_NOT_RUN, true) => new ComposerInstall(InstallEnd::CouldNotRun, $errors->output()),
            !$install->isSuccessful() => new ComposerInstall(InstallEnd::Failed, $errors->output()),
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

    /**
     * @return array<string, string|false>
     */
    private function environment(string $home): array
    {
        // Process adds every variable of getenv() and $_ENV that is not named here, so each of them is named as unset.
        $environment = array_fill_keys(array_map(strval(...), array_keys(getenv() + $_ENV)), false);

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
