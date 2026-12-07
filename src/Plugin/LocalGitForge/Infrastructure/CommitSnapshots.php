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

// The steps a boot and a probe share: a throwaway snapshot of a commit with a scratch home, its composer install and its processes, so what runs there never writes into the repository or the install's home.
final readonly class CommitSnapshots
{
    // Plugins stay on, because symfony/runtime writes vendor/autoload_runtime.php as one; a plugin is the commit's code like the code bin/instance boots.
    private const array INSTALL = ['composer', 'install', '--no-interaction', '--no-progress', '--no-scripts'];
    // The shell's codes for a command it cannot execute (126) or cannot find (127), because a missing or broken composer is the step's fault, never the commit's.
    private const array COULD_NOT_RUN = [126, 127];

    // An allowlist, so neither the install nor the commit's code gets a token of the booting install from its environment (COMPOSER_AUTH); HOME and COMPOSER_HOME are left out too, because Composer loads the install's auth.json from COMPOSER_HOME or from under HOME and a plugin of the commit reads those tokens through Composer's config, so both processes get a scratch home instead; COMPOSER_CACHE_DIR stays, so the package cache is shared when the install sets one.
    private const array INHERITED_VARIABLES = [
        'PATH', 'LANG', 'LC_ALL', 'LC_CTYPE', 'TZ', 'TMPDIR', 'COMPOSER_CACHE_DIR',
        'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy',
    ];

    private const string SCRATCH_HOME_SUFFIX = '-home';

    public function forgeFor(ChangeSource $source): LocalGitForge
    {
        return new LocalGitForge(LocalRepository::existingAt($source->repository, $source->base), new NameStatusParser());
    }

    // One empty home beside each snapshot, removed with it, so what Composer or the commit's code writes there (an auth.json, a config) reaches neither the install's home nor the next run; without a filesystem sandbox the commit's code can still compute the install's real home and read it, only what the environment and Composer hand over is removed here.
    /**
     * @template T
     *
     * @param Closure(string): T $work
     *
     * @return T
     */
    public function withSnapshotOf(LocalGitForge $forge, CommitId $commit, Closure $work): mixed
    {
        return $forge->withSnapshotOf($commit, function (string $snapshot) use ($work): mixed {
            $filesystem = new Filesystem();
            $filesystem->mkdir($this->homeOf($snapshot), 0o700);

            try {
                return $work($snapshot);
            } finally {
                $filesystem->remove($this->homeOf($snapshot));
            }
        });
    }

    // A sandbox that could not start is a composer that could not run, because that is the step's fault and never the commit's.
    public function install(string $snapshot, int $seconds, ?ProbeSandbox $sandbox = null): ComposerInstall
    {
        $install = $this->run(self::INSTALL, $snapshot, $seconds, $sandbox);

        return match (true) {
            !$install instanceof Process => new ComposerInstall(InstallEnd::TimedOut, ''),
            $sandbox instanceof ProbeSandbox && !ProbeSandbox::started($install) => new ComposerInstall(InstallEnd::CouldNotRun, 'the probe sandbox could not start: '.ProbeSandbox::errorOutputOf($install)),
            in_array($install->getExitCode(), self::COULD_NOT_RUN, true) => new ComposerInstall(InstallEnd::CouldNotRun, ProbeSandbox::errorOutputOf($install)),
            !$install->isSuccessful() => new ComposerInstall(InstallEnd::Failed, ProbeSandbox::errorOutputOf($install)),
            default => new ComposerInstall(InstallEnd::Installed, ''),
        };
    }

    // On a limit the process is killed at once, and in a sandbox that ends every process it started, because the sandbox's first process takes its namespace down with it.
    /**
     * @param list<string> $command
     */
    public function run(array $command, string $snapshot, int $seconds, ?ProbeSandbox $sandbox = null): ?Process
    {
        $home = $this->homeOf($snapshot);
        $process = new Process($sandbox?->around($command, $snapshot, $home) ?? $command, $snapshot, $this->environment($home), timeout: $seconds);

        // A commit's own process that passes its limit is the commit's failure (null), so a commit that hangs cannot switch a check off with a crash.
        try {
            $process->run();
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

        return [...$environment, 'HOME' => $home, 'COMPOSER_HOME' => $home];
    }
}
