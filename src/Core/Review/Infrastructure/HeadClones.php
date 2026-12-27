<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;
use Throwable;

// A clone of its own for each review job, because the round's checkout is a git worktree, whose .git file the job's script refuses, and for each catch-up review, because its round's checkout is gone.
final readonly class HeadClones
{
    private const int GIT_SECONDS = 300;

    // Kept to this form (the prefix, 32 lowercase hex digits, the suffix), because docker/job/review.sh refuses any other name.
    private const string DIFF_FILE_PREFIX = 'intakt-diff-';

    private const string DIFF_FILE_SUFFIX = '.diff';

    public function __construct(
        private Filesystem $filesystem,
        // Under the project folder like the jobs' prompts and output directories, because the engine mounts host paths.
        #[Autowire('%kernel.project_dir%/var/review-checkouts')]
        private string $folder,
        private HardenedGit $hardened = new HardenedGit(),
        private CloneAccess $access = new CloneAccess(),
    ) {
    }

    // The exact commit alone (depth 1), fetched into a fresh repository without a template, so the clone holds no other branch, no file of the host's git template, and its settings name no path on the host; in the source's object format; a random folder each, so two jobs never share one; every call hardened, because the head's .gitattributes (eol, ident, a filter) or a git setting of the host or the process (core.autocrlf) would change the committed bytes the job's script compares with the head.
    /**
     * @throws ProcessFailedException
     * @throws RepositoryAttributesRefused
     */
    public function cloneAt(string $checkout, CommitId $head): string
    {
        return $this->cloneInto($this->folder.'/head-'.bin2hex(random_bytes(16)), $checkout, $head);
    }

    // Named by the catch-up's run, because the review server, another process, finds the checkout by the id its credential names; a run's id is new each time, so it is as unique as a random name.
    /**
     * @throws ProcessFailedException
     * @throws RepositoryAttributesRefused
     */
    public function cloneForRun(Uuid $run, string $repository, CommitId $landed): string
    {
        return $this->cloneInto($this->pathOfRun($run), $repository, $landed);
    }

    // Null for the id of a round and for a run that ended or whose worker died. Asked of the run's hold and never of the folder, because a clone can stay behind.
    public function ofLiveRun(Uuid $run): ?string
    {
        $clone = $this->pathOfRun($run);

        return $this->access->isGranted($clone) ? $clone : null;
    }

    /**
     * @param list<string> $paths
     *
     * @throws ProcessFailedException
     * @throws RepositoryAttributesRefused
     */
    // Against the head's own tree, because a path on the file system follows a committed link, which could lead out of the checkout; a link and a submodule have modes of their own.
    public function holdsARegularFileOf(string $clone, CommitId $head, array $paths): bool
    {
        if ([] === $paths) {
            return false;
        }

        $tree = $this->run($this->hardened->call($clone, 'ls-tree', '-r', '-z', '--full-tree', $head->hash));
        $regular = [];
        foreach (explode("\0", $tree) as $entry) {
            if (1 === preg_match('/^(?:100644|100755) [^\t]*\t(?<path>.+)$/Ds', $entry, $match)) {
                $regular[] = $match['path'];
            }
        }

        return [] !== array_intersect($paths, $regular);
    }

    // A random name of the form the job's script allows, created anew (never opened when it exists), so no file of the head is overwritten or named; a short write fails the job, because a part of the diff would read as the whole.
    /**
     * @throws IOException
     */
    public function placeTheDiffIn(string $clone, string $diff): string
    {
        $name = self::DIFF_FILE_PREFIX.bin2hex(random_bytes(16)).self::DIFF_FILE_SUFFIX;
        $path = $clone.'/'.$name;
        // @, because a file that exists already is a failure this method reports itself.
        $file = @fopen($path, 'x');
        if (false === $file) {
            throw new IOException('The diff file cannot be created in the review checkout.', path: $path);
        }
        $written = fwrite($file, $diff);
        $closed = fclose($file);

        return strlen($diff) === $written && $closed ? $name : throw new IOException('The diff file was not written whole.', path: $path);
    }

    public function remove(string $clone): void
    {
        $this->filesystem->remove($clone);
    }

    /**
     * @throws ProcessFailedException
     * @throws RepositoryAttributesRefused
     */
    private function cloneInto(string $clone, string $source, CommitId $head): string
    {
        $format = $this->objectFormatOf($source);
        $this->filesystem->mkdir($this->folder, 0o700);

        // Any failure, also a timeout, removes the partial clone, so no head is left on the host.
        try {
            $this->filesystem->mkdir($clone, 0o700);
            $this->run($this->hardened->call($clone, '--git-dir=.git', 'init', '--quiet', '--template=', '--object-format='.$format));
            $fetch = $this->hardened->call($clone, 'fetch', '--quiet', '--no-tags', '--depth=1', $source, $head->hash);
            // Only for the fetch, because HardenedGit allows no protocol at all and the fetch reads the source by its path.
            $this->run(new GitCall($fetch->command, $fetch->directory, $fetch->environment->with(GIT_ALLOW_PROTOCOL: 'file')));
            $this->run($this->hardened->call($clone, '-c', 'core.autocrlf=false', '-c', 'advice.detachedHead=false', 'checkout', '--quiet', '--detach', $head->hash));

            // Boundary: any failure, also an unexpected one, must remove the partial clone before it ends the job.
        } catch (Throwable $failed) {
            $this->removeAfter($clone, $failed);
        }

        return $clone;
    }

    private function pathOfRun(Uuid $run): string
    {
        return $this->folder.'/landed-'.$run->toRfc4122();
    }

    // The source's own format, because a head of a SHA-256 repository cannot be fetched into a SHA-1 one; git init refuses a format it does not know.
    /**
     * @throws ProcessFailedException
     * @throws RepositoryAttributesRefused
     */
    private function objectFormatOf(string $checkout): string
    {
        return trim($this->run($this->hardened->call($checkout, 'rev-parse', '--show-object-format')));
    }

    /**
     * @throws ProcessFailedException
     */
    private function run(GitCall $call): string
    {
        return new Process([...$call->command], $call->directory, [...$call->environment], null, self::GIT_SECONDS)->mustRun()->getOutput();
    }

    // The failure that ended the clone is rethrown even when the removal fails too, because it is the cause the job must report.
    private function removeAfter(string $clone, Throwable $failed): never
    {
        try {
            $this->remove($clone);
        } catch (IOException) {
            throw $failed;
        }

        throw $failed;
    }
}
