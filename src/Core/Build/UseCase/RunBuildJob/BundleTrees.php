<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Closure;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

// The content the bundle's tips changed against the commit the build started from, read in a scratch repository of the orchestrator's own, because the builder wrote the bundle, and a commit that changes no content, whitespace included, is no progress.
final readonly class BundleTrees
{
    // The hand-back check's bound (BundleFile::HEADER_LIMIT), so a file that is no bundle is never read whole.
    private const int HEADER_LIMIT = 1048576;

    // The build script's bound on its own bundle step, so a crafted pack cannot hold the job's end.
    private const int SECONDS = 30;

    // The build script bundles one branch; a few more tips still read, and many cannot hold the job's end with one diff each.
    private const int MOST_TIPS = 8;

    // 64 MiB in the 512-byte blocks of POSIX `ulimit -f`: index-pack copies each delta base a thin pack leaves out from the clone into the pack, so the bundle's own size does not bound the scratch folder.
    private const int MOST_FILE_BLOCKS = 131072;

    private const string SHA256 = "/\\A# v3 git bundle\n(?:@[^\n]*\n)*@object-format=sha256(?:\n|\\z)/";

    private const string ID = '/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D';

    private const string TIP = '/^([0-9a-f]{40}|[0-9a-f]{64}) \S+$/D';

    public function __construct(
        private HardenedGit $hardened,
        private Filesystem $filesystem,
        private ChangedFiles $changedFiles,
        private StrippedBlobs $blobs,
    ) {
    }

    // The empty fingerprint for no change of content and for anything git cannot read, never the commit ids, because an untrusted figure may only make the build look idle sooner.
    public function fingerprintOf(?string $bundle, string $clone): string
    {
        // One byte more than the limit, so a header of exactly the limit still shows its end.
        $header = substr($bundle ?? '', 0, self::HEADER_LIMIT + 1);
        $end = strpos($header, "\n\n");

        if (null === $bundle || false === $end) {
            return '';
        }

        try {
            return $this->changesIn($bundle, $this->formatOf(substr($header, 0, $end)), $clone);
        } catch (ExceptionInterface|IOException|RepositoryAttributesRefused) {
            return '';
        }
    }

    private function formatOf(string $header): string
    {
        return 1 === preg_match(self::SHA256, $header) ? 'sha256' : 'sha1';
    }

    private function changesIn(string $bundle, string $format, string $clone): string
    {
        $scratch = $this->filesystem->tempnam(sys_get_temp_dir(), 'intakt-bundle-trees-');

        try {
            $this->filesystem->remove($scratch);
            $this->filesystem->mkdir($scratch.'/repository', 0o700);
            $this->filesystem->dumpFile($scratch.'/handback.bundle', $bundle);

            return $this->fingerprintIn($scratch, $format, $clone);
        } finally {
            $this->filesystem->remove($scratch);
        }
    }

    private function fingerprintIn(string $scratch, string $format, string $clone): string
    {
        $repository = $scratch.'/repository';
        // The clone's objects as an alternate, because the bundle leaves out the commits the build started from; the clone is the job's read-only input, never the builder's copy.
        $alternate = ['GIT_ALTERNATE_OBJECT_DIRECTORIES' => '"'.addcslashes($clone.'/.git/objects', "\0..\37\"\\").'"'];
        // The clone's head is where the build started, because the job mounts the clone read-only.
        $start = trim($this->output($this->processOf($this->hardened->call($clone, 'rev-parse', '--verify', '--end-of-options', 'HEAD^{commit}'), [])) ?? '');

        // No template, so nothing of the system's template folder, such as an info/attributes, reaches the scratch repository.
        if (1 !== preg_match(self::ID, $start) || null === $this->output($this->processOf($this->hardened->callInBareRepository($repository, 'init', '--quiet', '--bare', '--template=', '--object-format='.$format), []))) {
            return '';
        }

        $tips = $this->tipsIn($this->output($this->unbundling($this->hardened->callInBareRepository($repository, 'bundle', 'unbundle', $scratch.'/handback.bundle'), $alternate)) ?? '');

        if ([] === $tips || count($tips) > self::MOST_TIPS) {
            return '';
        }

        $files = [];
        // Shared by all tips, so eight tips cannot hold eight times what one may.
        $room = ChangedFiles::ROOM;
        foreach ($tips as $tip) {
            $changed = $this->read($this->processOf($this->hardened->callInBareRepository($repository, 'diff', '--raw', '-z', '--no-abbrev', '--no-renames', '--no-ext-diff', '--no-textconv', $start, $tip, '--'), $alternate), fn (iterable $output): ?array => $this->changedFiles->in($output, $room));

            if (null === $changed) {
                return '';
            }

            $files[] = $changed;
            $room = $this->changedFiles->roomLeft($changed, $room);
        }

        $hashes = $this->strippedHashesOf($this->processOf($this->hardened->callInBareRepository($repository, 'cat-file', '--batch'), $alternate), $files);

        return null === $hashes ? '' : $this->hashOf(array_map(fn (array $changed): string => $this->changeOf($changed, $hashes), $files));
    }

    /**
     * @param array<string, string> $objects
     */
    private function processOf(GitCall $call, array $objects): Process
    {
        return new Process([...$call->command], $call->directory, [...$call->environment, ...$objects], null, self::SECONDS);
    }

    private function output(Process $process): ?string
    {
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : null;
    }

    // A write past the limit kills git, so the unbundle fails instead of filling the scratch folder.
    /**
     * @param array<string, string> $objects
     */
    private function unbundling(GitCall $call, array $objects): Process
    {
        return new Process(['/bin/sh', '-c', 'ulimit -f '.self::MOST_FILE_BLOCKS.' && exec "$@"', 'sh', ...$call->command], $call->directory, [...$call->environment, ...$objects], null, self::SECONDS);
    }

    /**
     * @return list<string>
     */
    private function tipsIn(string $listing): array
    {
        $ids = [];
        foreach (explode("\n", $listing) as $line) {
            if (1 === preg_match(self::TIP, $line, $tip)) {
                $ids[] = $tip[1];
            }
        }

        return array_values(array_unique($ids));
    }

    // Read as git prints, and git stopped once the reader refuses its output, so output of any size never sits in memory whole.
    /**
     * @template T
     *
     * @param Closure(iterable<string>): (T|null) $reader
     *
     * @return T|null
     */
    private function read(Process $process, Closure $reader): mixed
    {
        $process->start();
        $read = $reader($process->getIterator(Process::ITER_SKIP_ERR));

        if (null === $read) {
            $process->stop(0);

            return null;
        }

        $process->wait();

        return $process->isSuccessful() ? $read : null;
    }

    // Keyed by blob id, so each file's content before and after is read once however many tips name it.
    /**
     * @param list<list<array{string, string, string}>> $files
     *
     * @return array<string, string>|null
     */
    private function strippedHashesOf(Process $process, array $files): ?array
    {
        $ids = array_values(array_unique(array_merge(...array_map(static fn (array $changed): array => [...array_column($changed, 1), ...array_column($changed, 2)], $files))));
        // The id of no file, before it was added or after it was removed, as the hash of an empty file, so adding a file of only whitespace is no change either.
        $none = array_filter($ids, static fn (string $id): bool => '' === trim($id, '0'));
        $blobs = array_values(array_diff($ids, $none));
        $hashes = [] === $blobs ? [] : $this->read($process->setInput(implode("\n", $blobs)."\n"), $this->blobs->hashesOf(...));

        if (null === $hashes || count($hashes) !== count($blobs)) {
            return null;
        }

        return [...array_fill_keys($none, $this->blobs->hashOfNoBlob()), ...array_combine($blobs, $hashes)];
    }

    // Each file whose content without whitespace changed, its path length-prefixed, because a path may hold any byte but NUL.
    /**
     * @param list<array{string, string, string}> $changed
     * @param array<string, string>               $hashes
     */
    private function changeOf(array $changed, array $hashes): string
    {
        $changes = [];
        foreach ($changed as [$path, $before, $after]) {
            if ($hashes[$before] !== $hashes[$after]) {
                $changes[] = strlen($path).':'.$path.$hashes[$after];
            }
        }

        sort($changes, SORT_STRING);

        return [] === $changes ? '' : hash('sha256', implode("\n", $changes));
    }

    /**
     * @param list<string> $changes
     */
    private function hashOf(array $changes): string
    {
        $changes = array_values(array_unique(array_filter($changes, static fn (string $change): bool => '' !== $change)));
        sort($changes, SORT_STRING);

        return [] === $changes ? '' : hash('sha256', implode("\n", $changes));
    }
}
