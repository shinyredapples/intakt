<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Symfony\Component\Process\Process;

// Runs one step of a probe in new user, mount and PID namespaces: the folders it hides (the live repository, its Git metadata, the homes and the folder of the booting install) are covered with empty ones there, so neither the commit's Composer plugins nor its probe read a credential from them or write into the repository, and ending the step ends every process it started.
final readonly class ProbeSandbox
{
    // On standard error before the step starts, so a sandbox that could not start is told apart from a step that failed.
    public const string READY = 'intakt probe sandbox ready';

    // --mount-proc, because the host's /proc would hand over the folders of every process of the same user through their cwd and root links.
    private const array NAMESPACES = ['unshare', '--map-root-user', '--mount', '--pid', '--fork', '--kill-child', '--mount-proc'];

    // The snapshot, the scratch home and the package cache are opened before anything is hidden and bound back from those descriptors, because they may lie inside a hidden folder; --no-canonicalize, because mount would otherwise resolve the descriptor to the path the hiding just covered.
    private const string SETUP = <<<'SH'
        set -e
        snapshot=$1 home=$2 cache=$3
        shift 3
        exec 3<"$snapshot" 4<"$home"
        if [ -n "$cache" ] && [ -d "$cache" ]; then exec 5<"$cache"; else cache=; fi
        while [ "$1" != -- ]; do
            if [ -d "$1" ]; then mount -t tmpfs intakt-hidden "$1"; fi
            shift
        done
        shift
        mkdir -p "$snapshot" "$home"
        mount --no-canonicalize --bind /proc/self/fd/3 "$snapshot"
        mount --no-canonicalize --bind /proc/self/fd/4 "$home"
        if [ -n "$cache" ]; then mkdir -p "$cache"; mount --no-canonicalize --bind /proc/self/fd/5 "$cache"; fi
        exec 3<&- 4<&- 5<&-
        cd "$snapshot"
        echo 'intakt probe sandbox ready' >&2
        exec "$@"
        SH;

    /**
     * @param list<string> $hidden
     */
    public function __construct(
        private array $hidden,
        // Only the probe's own run is offline, because the install fetches the commit's packages.
        private bool $offline,
    ) {
    }

    /**
     * @param list<string> $command
     *
     * @return list<string>
     */
    public function around(array $command, string $snapshot, string $home): array
    {
        $cache = getenv('COMPOSER_CACHE_DIR');

        return [
            ...self::NAMESPACES,
            ...($this->offline ? ['--net'] : []),
            'sh', '-c', self::SETUP, 'sh',
            $snapshot, $home, false === $cache ? '' : $cache,
            ...$this->hidden,
            '--',
            ...$command,
        ];
    }

    public static function started(Process $process): bool
    {
        return str_starts_with($process->getErrorOutput(), self::READY."\n");
    }

    // Without the ready line, so a failed step reports only what the step itself wrote.
    public static function errorOutputOf(Process $process): string
    {
        $errors = $process->getErrorOutput();

        return trim(self::started($process) ? substr($errors, strlen(self::READY) + 1) : $errors);
    }
}
