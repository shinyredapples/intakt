<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

// The trees of the bundle's tips, read in a scratch repository of the orchestrator's own, because the builder wrote the bundle, and a commit that changes no tree is no progress.
final readonly class BundleTrees
{
    // The hand-back check's bound (BundleFile::HEADER_LIMIT), so a file that is no bundle is never read whole.
    private const int HEADER_LIMIT = 1048576;

    // The build script's bound on its own bundle step, so a crafted pack cannot hold the job's end.
    private const int SECONDS = 30;

    private const string SHA256 = "/\\A# v3 git bundle\n(?:@[^\n]*\n)*@object-format=sha256(?:\n|\\z)/";

    private const string TIP = '/^([0-9a-f]{40}|[0-9a-f]{64}) \S+$/D';

    public function __construct(
        private HardenedGit $hardened,
        private Filesystem $filesystem,
    ) {
    }

    // The empty fingerprint for anything git cannot read, never the commit ids, because an untrusted figure may only make the build look idle sooner.
    public function fingerprintOf(?string $bundle, string $clone): string
    {
        // One byte more than the limit, so a header of exactly the limit still shows its end.
        $header = substr($bundle ?? '', 0, self::HEADER_LIMIT + 1);
        $end = strpos($header, "\n\n");

        if (null === $bundle || false === $end) {
            return '';
        }

        try {
            return $this->treesIn($bundle, $this->formatOf(substr($header, 0, $end)), $clone);
        } catch (IOException|ProcessSignaledException|ProcessTimedOutException) {
            return '';
        }
    }

    private function formatOf(string $header): string
    {
        return 1 === preg_match(self::SHA256, $header) ? 'sha256' : 'sha1';
    }

    private function treesIn(string $bundle, string $format, string $clone): string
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

        // No template, so nothing of the system's template folder, such as an info/attributes, reaches the scratch repository.
        if (null === $this->output($this->hardened->callInBareRepository($repository, 'init', '--quiet', '--bare', '--template=', '--object-format='.$format), [])) {
            return '';
        }

        $ids = $this->tipsIn($this->output($this->hardened->callInBareRepository($repository, 'bundle', 'unbundle', $scratch.'/handback.bundle'), $alternate) ?? '');

        if ([] === $ids) {
            return '';
        }

        $trees = $this->output($this->hardened->callInBareRepository($repository, 'rev-parse', '--verify', '--end-of-options', ...array_map(static fn (string $id): string => $id.'^{tree}', $ids)), $alternate);

        return null === $trees ? '' : $this->hashOf(explode("\n", trim($trees)));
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

    /**
     * @param list<string> $trees
     */
    private function hashOf(array $trees): string
    {
        sort($trees, SORT_STRING);

        return hash('sha256', implode("\n", array_unique($trees)));
    }
}
