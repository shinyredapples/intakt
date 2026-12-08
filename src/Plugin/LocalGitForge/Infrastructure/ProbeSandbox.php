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

    // --net cuts IP networking and abstract Unix sockets, not a socket bound to a path, so the probe also gets the runtime folders covered, where the install's user and its services (a container engine, a database) keep theirs.
    private const string WITHOUT_NETWORK = '--net';

    // /var/run only when it is a folder of its own, because as a link to /run the cover over /run hides it already.
    private const array RUNTIME_FOLDERS = ['/run', '/var/run'];

    // Unset for the probe, because without network a proxy does nothing there except hand its URL, and any credentials in it, to the commit's code; the install keeps them to download packages.
    private const array WITHOUT_PROXY = ['env', '-u', 'HTTP_PROXY', '-u', 'HTTPS_PROXY', '-u', 'NO_PROXY', '-u', 'http_proxy', '-u', 'https_proxy', '-u', 'no_proxy', '--'];

    // The snapshot, the scratch home and the package cache are opened before anything is hidden and bound back from those descriptors, because they may lie inside a hidden folder; all three arrive resolved and HOME, COMPOSER_HOME and COMPOSER_CACHE_DIR are set to those paths, because a link outside the hidden folders that points into one dangles once the folder is covered; --no-canonicalize, because mount would otherwise resolve the descriptor to the path the hiding just covered. The package cache is bound back read-only, and only for the install, because the commit's Composer plugins could otherwise change packages that later installs reuse; COMPOSER_CACHE_DIR is unset when no shared cache folder exists and always for the probe, because the commit's code could otherwise create the shared cache at that path for later installs, so Composer falls back to the scratch home's cache, which goes with the run. setpriv drops every capability before the step, because the namespace's root could otherwise unmount the covers and reach the hidden folders again; the ready line comes from inside setpriv, so a drop that fails is a sandbox that could not start. COMPOSER_ALLOW_SUPERUSER, because Composer turns plugins off for root, and root here is only the namespace's, mapped to the install's own user. LIBMOUNT_FORCE_MOUNT2, because mount otherwise uses the descriptor-based mount calls (fsopen, open_tree, move_mount), which a seccomp filter like Docker's refuses without CAP_SYS_ADMIN outside the namespace while it allows mount(2); it is unset again so the step does not inherit it.
    private const string SETUP = <<<'SH'
        set -e
        export COMPOSER_ALLOW_SUPERUSER=1 LIBMOUNT_FORCE_MOUNT2=always
        snapshot=$1 home=$2 cache=$3
        shift 3
        exec 3<"$snapshot" 4<"$home"
        export HOME="$home" COMPOSER_HOME="$home"
        if [ -n "$cache" ] && [ -d "$cache" ]; then exec 5<"$cache"; export COMPOSER_CACHE_DIR="$cache"; else cache=; unset COMPOSER_CACHE_DIR; fi
        while [ "$1" != -- ]; do
            if [ -d "$1" ]; then mount -t tmpfs intakt-hidden "$1"; fi
            shift
        done
        shift
        mkdir -p "$snapshot" "$home"
        mount --no-canonicalize --bind /proc/self/fd/3 "$snapshot"
        mount --no-canonicalize --bind /proc/self/fd/4 "$home"
        if [ -n "$cache" ]; then
            mkdir -p "$cache"
            mount --no-canonicalize --bind /proc/self/fd/5 "$cache"
            mount -o remount,bind,ro "$cache"
            export COMPOSER_CACHE_READ_ONLY=1
        fi
        exec 3<&- 4<&- 5<&-
        cd "$snapshot"
        unset LIBMOUNT_FORCE_MOUNT2
        exec setpriv --bounding-set=-all --inh-caps=-all --no-new-privs -- sh -c 'echo "intakt probe sandbox ready" >&2; exec "$@"' sh "$@"
        SH;

    /**
     * @param list<string> $hidden
     */
    public function __construct(
        public string $snapshot,
        public string $home,
        private array $hidden,
    ) {
    }

    // With the network, because the install fetches the commit's packages, and with the package cache read-only.
    /**
     * @param list<string> $command
     *
     * @return list<string>
     */
    public function around(array $command): array
    {
        return [...self::NAMESPACES, ...$this->setUpThen($command, $this->cacheHidingNothing(), $this->hidden)];
    }

    // Without the package cache, hidden like the other folders, because the probe needs no package and must change none, with the runtime folders hidden too, and without the proxy variables.
    /**
     * @param list<string> $command
     *
     * @return list<string>
     */
    public function offlineAround(array $command): array
    {
        $cache = $this->sharedCache();
        $runtime = array_values(array_filter(self::RUNTIME_FOLDERS, static fn (string $folder): bool => is_dir($folder) && !is_link($folder)));

        return [...self::NAMESPACES, self::WITHOUT_NETWORK, ...$this->setUpThen([...self::WITHOUT_PROXY, ...$command], '', [...$this->hidden, ...$runtime, ...('' === $cache ? [] : [$cache])])];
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

    // The shared package cache only when COMPOSER_CACHE_DIR names an existing folder by an absolute path, and then resolved: a relative path names a folder inside each project, not a cache shared with later installs, and the setup would look it up again from the export, where the commit's own folder of that name would stand in; a value that does not resolve could also be read by the setup as one of its own operands.
    private function sharedCache(): string
    {
        $cache = getenv('COMPOSER_CACHE_DIR');
        $resolved = false === $cache || !str_starts_with($cache, '/') ? false : realpath($cache);

        return false === $resolved || !is_dir($resolved) ? '' : $resolved;
    }

    // No shared cache when a hidden folder lies in it or is the cache itself, because binding the cache back would show that folder's real contents under it again; Composer then caches in the scratch home, as without COMPOSER_CACHE_DIR. Compared resolved, because a link or a trailing slash in either path would hide the overlap.
    private function cacheHidingNothing(): string
    {
        $resolved = $this->sharedCache();

        if ('' === $resolved) {
            return '';
        }

        $prefix = rtrim($resolved, '/').'/';

        foreach ($this->hidden as $folder) {
            $hidden = realpath($folder);

            if (false !== $hidden && ($hidden === $resolved || str_starts_with($hidden.'/', $prefix))) {
                return '';
            }
        }

        return $resolved;
    }

    // As given when it does not exist, because resolving would turn it into an empty path, which the setup would bind nothing to.
    private function resolvedOr(string $path): string
    {
        $resolved = '' === $path ? false : realpath($path);

        return false === $resolved ? $path : $resolved;
    }

    /**
     * @param list<string> $command
     * @param list<string> $hidden
     *
     * @return list<string>
     */
    private function setUpThen(array $command, string $cache, array $hidden): array
    {
        return ['sh', '-c', self::SETUP, 'sh', $this->resolvedOr($this->snapshot), $this->resolvedOr($this->home), $cache, ...$hidden, '--', ...$command];
    }
}
