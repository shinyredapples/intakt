<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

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

    private const string SHA256 = "/\\A# v3 git bundle\n(?:@[^\n]*\n)*@object-format=sha256(?:\n|\\z)/";

    private const string ID = '/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D';

    private const string TIP = '/^([0-9a-f]{40}|[0-9a-f]{64}) \S+$/D';

    public function __construct(
        private HardenedGit $hardened,
        private Filesystem $filesystem,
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
        $start = trim($this->output($this->hardened->call($clone, 'rev-parse', '--verify', '--end-of-options', 'HEAD^{commit}'), []) ?? '');

        // No template, so nothing of the system's template folder, such as an info/attributes, reaches the scratch repository.
        if (1 !== preg_match(self::ID, $start) || null === $this->output($this->hardened->callInBareRepository($repository, 'init', '--quiet', '--bare', '--template=', '--object-format='.$format), [])) {
            return '';
        }

        $tips = array_values(array_unique($this->tipsIn($this->output($this->hardened->callInBareRepository($repository, 'bundle', 'unbundle', $scratch.'/handback.bundle'), $alternate) ?? '')));

        if ([] === $tips || count($tips) > self::MOST_TIPS) {
            return '';
        }

        $changes = [];
        foreach ($tips as $tip) {
            $change = $this->changeOf($this->hardened->callInBareRepository($repository, 'diff', '--ignore-all-space', '--ignore-blank-lines', '--unified=0', '--binary', '--no-renames', '--no-ext-diff', '--no-textconv', '--no-color', $start, $tip, '--'), $alternate);

            if (null === $change) {
                return '';
            }

            $changes[] = $change;
        }

        return $this->hashOf($changes);
    }

    /**
     * @param array<string, string> $objects
     */
    private function output(GitCall $call, array $objects): ?string
    {
        $process = new Process([...$call->command], $call->directory, [...$call->environment, ...$objects], null, self::SECONDS);
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : null;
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

        return $ids;
    }

    // Hashed as git prints it, so a diff of any size never sits in memory whole; content lines are never empty, so the hash of nothing means no change of content.
    /**
     * @param array<string, string> $objects
     */
    private function changeOf(GitCall $call, array $objects): ?string
    {
        $process = new Process([...$call->command], $call->directory, [...$call->environment, ...$objects], null, self::SECONDS);
        $process->start();
        $context = hash_init('sha256');
        $line = DiffLine::begun();

        foreach ($process->getIterator(Process::ITER_SKIP_ERR) as $chunk) {
            $line = $line->fed($context, $chunk);
        }

        $line->fed($context, "\n");
        $change = hash_final($context);

        if (!$process->isSuccessful()) {
            return null;
        }

        return hash('sha256', '') === $change ? '' : $change;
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
