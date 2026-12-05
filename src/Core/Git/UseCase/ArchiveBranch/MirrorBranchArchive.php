<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\ArchiveBranch;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Git\Contract\ArchivedBranch;
use Intakt\Core\Git\Contract\BranchArchive;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BranchNotArchived;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\GitServices;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MirroredHead;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockFailure;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessFailure;
use Symfony\Component\Process\Process;

final readonly class MirrorBranchArchive implements BranchArchive
{
    private const string REF_PREFIX = 'refs/intakt/archive/';

    // The shape `freeRef()` writes; the branch is the whole rest, because a branch name may hold a slash.
    private const string ARCHIVE_REF = '#^refs/intakt/archive/(?<moment>\d{8}T\d{6}Z)(?:-(?<count>[1-9]\d*))?/(?<branch>.+)$#sD';

    private const float TIMEOUT = 60.0;

    public function __construct(
        private HardenedGit $hardened,
        private Filesystem $filesystem,
        private LockFactory $locks,
        private ClockInterface $clock,
        private Mirrors $mirrors,
        #[Autowire(service: GitServices::BRANCH_ARCHIVES)]
        private Mirrors $archives,
    ) {
    }

    public function archive(MirroredHead $head): ArchivedBranch
    {
        try {
            $mirror = $this->mirrors->pathOf($head->project);
            $archive = $this->archives->pathOf($head->project);
            $lock = $this->locks->createLock('git-branch-archive-'.$head->project);
            $lock->acquire(true);
        } catch (ProjectNameRefused|LockFailure $refused) {
            throw BranchNotArchived::because($refused->getMessage(), $refused);
        }

        try {
            return $this->keep($head, $mirror, $archive);
        } catch (IOException|ProcessFailure|RepositoryAttributesRefused $failed) {
            throw BranchNotArchived::because($failed->getMessage(), $failed);
        } finally {
            $lock->release();
        }
    }

    public function newestOf(string $project, string $branch): ArchivedBranch
    {
        try {
            $archive = $this->archives->pathOf($project);
        } catch (ProjectNameRefused $refused) {
            throw BranchNotArchived::because($refused->getMessage(), $refused);
        }

        if (!is_dir($archive)) {
            throw BranchNotArchived::because(sprintf('the project "%s" has no branch archive', $project));
        }

        try {
            $listing = $this->mustRun(['for-each-ref', '--format=%(refname)%00%(objectname)', self::REF_PREFIX], $archive);
        } catch (ProcessFailure|RepositoryAttributesRefused $failed) {
            throw BranchNotArchived::because($failed->getMessage(), $failed);
        }

        return $this->newestIn($listing, $branch) ?? throw BranchNotArchived::because(sprintf('the project "%s" has no archive of the branch "%s"', $project, $branch));
    }

    private function keep(MirroredHead $head, string $mirror, string $archive): ArchivedBranch
    {
        // Every archive run asks the mirror through the hardened call, so a mirror with repository attributes is refused also after the archive exists.
        $this->mustRun(['rev-parse', '--git-dir'], $mirror);
        $this->createArchiveLike($mirror, $archive);
        $this->copyObjects($head->head->commit, $mirror, $archive);
        $this->mustBeCommit($head->head->commit, $archive);
        $moment = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $ref = $this->freeRef($moment, $head->head, $archive);

        if (null === $this->heldBy($ref, $archive)) {
            // The empty old value makes the write create the ref only, so an archive is never moved.
            $this->mustRun(['update-ref', $ref, $head->head->commit, ''], $archive);
        }

        $this->mustHold($ref, $head->head->commit, $archive);

        return new ArchivedBranch($ref, $head->head, $moment);
    }

    /**
     * @param list<string> $arguments
     */
    private function mustRun(array $arguments, string $repository): string
    {
        return $this->run($this->hardened->callInBareRepository($repository, ...$arguments));
    }

    private function createArchiveLike(string $mirror, string $archive): void
    {
        if (is_file($archive.'/HEAD') && is_dir($archive.'/objects') && is_dir($archive.'/refs')) {
            return;
        }

        if (!is_dir($mirror)) {
            throw BranchNotArchived::because('the project has no mirror to copy the head from');
        }

        // The mirror's object format, because a fetch cannot copy objects between two formats.
        $format = trim($this->mustRun(['rev-parse', '--show-object-format'], $mirror));
        $this->filesystem->mkdir($archive);
        $this->mustRun(['init', '--quiet', '--object-format='.$format], $archive);
    }

    private function copyObjects(string $commit, string $mirror, string $archive): void
    {
        // A local fetch by name, with no remote saved and no ref written, so the archive never knows an address and never mirrors a remote's refs.
        $call = $this->hardened->callInBareRepository($archive, 'fetch', '--quiet', '--no-tags', '--no-write-fetch-head', '--', $mirror, $commit);
        // HardenedGit allows no protocol, so the fetch names the one it needs: the mirror is a folder of this install.
        $this->run(new GitCall($call->command, $call->directory, $call->environment->with(GIT_ALLOW_PROTOCOL: 'file')));
    }

    private function mustBeCommit(string $commit, string $archive): void
    {
        // The object itself must be a commit: a rev-parse peel would let an annotated tag through.
        if ('commit' !== trim($this->mustRun(['cat-file', '-t', $commit], $archive))) {
            throw BranchNotArchived::because(sprintf('%s is not a commit', $commit));
        }
    }

    // Two heads of one branch, or a branch and its child, archived in the same second would meet at one name, so the later one counts up.
    private function freeRef(DateTimeImmutable $moment, BranchHead $head, string $archive): string
    {
        $base = self::REF_PREFIX.$moment->format('Ymd\THis\Z');

        for ($count = 1;; ++$count) {
            $ref = (1 === $count ? $base : $base.'-'.$count).'/'.$head->branch;
            $held = $this->heldBy($ref, $archive);

            if ($held === $head->commit || (null === $held && !$this->overlaps($ref, $archive))) {
                return $ref;
            }
        }
    }

    private function heldBy(string $ref, string $archive): ?string
    {
        $process = $this->start($this->hardened->callInBareRepository($archive, 'rev-parse', '--verify', '--quiet', $ref));

        return $process->isSuccessful() ? trim($process->getOutput()) : null;
    }

    // Git cannot hold a ref and a ref below it, in either order.
    private function overlaps(string $ref, string $archive): bool
    {
        $names = explode("\n", trim($this->mustRun(['for-each-ref', '--format=%(refname)', self::REF_PREFIX], $archive)));

        return array_any($names, static fn (string $name): bool => '' !== $name && (str_starts_with($name, $ref.'/') || str_starts_with($ref, $name.'/')));
    }

    private function mustHold(string $ref, string $commit, string $archive): void
    {
        $held = trim($this->mustRun(['rev-parse', '--verify', '--quiet', $ref.'^{commit}'], $archive));

        if ($held !== $commit) {
            throw BranchNotArchived::because(sprintf('%s does not hold %s', $ref, $commit));
        }
    }

    private function run(GitCall $call): string
    {
        $process = $this->start($call);

        if (!$process->isSuccessful()) {
            throw BranchNotArchived::because(trim($process->getErrorOutput()));
        }

        return $process->getOutput();
    }

    private function start(GitCall $call): Process
    {
        $process = new Process([...$call->command], $call->directory, [...$call->environment], null, self::TIMEOUT);
        $process->run();

        return $process;
    }

    private function newestIn(string $listing, string $branch): ?ArchivedBranch
    {
        $archives = array_values(array_filter(array_map(fn (string $line): ?array => $this->archiveOf($line, $branch), explode("\n", trim($listing)))));
        // The moment first, then the count as a number, so `-10` is newer than `-9`.
        usort($archives, static fn (array $one, array $other): int => [$other['moment'], $other['count']] <=> [$one['moment'], $one['count']]);
        $newest = array_first($archives);

        return null === $newest ? null : new ArchivedBranch($newest['ref'], new BranchHead($branch, $newest['commit']), $this->momentOf($newest['moment']));
    }

    /**
     * @return array{ref: string, commit: string, moment: string, count: int}|null
     */
    private function archiveOf(string $line, string $branch): ?array
    {
        [$ref, $commit] = [...explode("\0", $line, 2), ''];

        if (1 !== preg_match(self::ARCHIVE_REF, $ref, $parts) || $parts['branch'] !== $branch) {
            return null;
        }

        // A count of 1 when there is none, because `freeRef()` writes no count for the first archive of a second.
        return ['ref' => $ref, 'commit' => $commit, 'moment' => $parts['moment'], 'count' => '' === $parts['count'] ? 1 : (int) $parts['count']];
    }

    private function momentOf(string $moment): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $moment, new DateTimeZone('UTC'));

        if (false === $parsed || $parsed->format('Ymd\THis\Z') !== $moment) {
            throw BranchNotArchived::because(sprintf('the archive moment %s cannot be read', $moment));
        }

        return $parsed;
    }
}
