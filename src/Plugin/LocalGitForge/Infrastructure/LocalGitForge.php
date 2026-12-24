<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\GitStream;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\NetworkGitFailed;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Lanes\Contract\HeldBaseWhen;
use Intakt\Core\Lanes\Contract\WholeChange;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\BinaryFiles;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangedFile;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\Diff;
use Intakt\Plugin\Forge\Contract\FileContent;
use Intakt\Plugin\Forge\Contract\FileNotFoundAtHead;
use Intakt\Plugin\Forge\Contract\Forge;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadMove;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use NoDiscard;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;
use Throwable;

final readonly class LocalGitForge implements Forge, AuthorTrust
{
    // Named apart from the snapshots withSnapshotOf() removes itself, so the removal after the judge never races a command that removes its own.
    public const string KEPT_SNAPSHOT_PREFIX = 'intakt-kept-review-';

    private const string SNAPSHOT_PREFIX = 'intakt-review-';
    private const string EXPORT_PREFIX = 'intakt-export-';
    private const string ERRORS_PREFIX = 'intakt-git-errors-';
    private const int MOST_ERROR_BYTES = 4096;
    private const int TIMEOUT_SECONDS = 60;
    private const int REFERENCE_MISSING = 2;
    private const int REFERENCE_INVALID = 1;
    private const int NOT_AN_ANCESTOR = 1;
    // More unchanged lines around an edit than any page has, because git has no option for the whole file.
    private const int WHOLE_PAGE = 1_000_000;

    // For all of one change's reads together, blobs included: eight times the size PushedHeadSize still measures, so a few megabytes of images leave the measure as they are, and low enough that the copies made of the worst change, one whose every byte is written as an escape, stay under the worker's 512 MB.
    private const int MOST_BYTES_READ = 32_000_000;

    // Every file is text to git, because an attribute or git's guess from the first bytes would decide what is binary, which BinaryFiles decides from all the bytes of both blobs; submodules are never ignored, because diff.ignoreSubmodules would hide a changed submodule commit.
    private const array DIFF_OPTIONS = ['--no-color', '--no-ext-diff', '--no-textconv', '--text', '--no-renames', '--ignore-submodules=none'];

    // Because a name that is not ASCII is then written in escapes, so a file's header is UTF-8 whatever bytes its name holds.
    private const array QUOTED_NAMES = ['-c', 'core.quotePath=true'];

    // Because a merge attribute that is set picks git's own text merge, while merge.default, even "text", picks a driver the repository's config defines and git would run it.
    private const string BUILTIN_MERGE_ATTRIBUTES = __DIR__.'/builtin-merge.gitattributes';

    // Because the reviewers must read the head's bytes, which a line-ending conversion or a sparse checkout the repository configures would change or leave out.
    private const array SNAPSHOT_AS_COMMITTED = ['-c', 'core.autocrlf=false', '-c', 'core.eol=lf', '-c', 'core.sparseCheckout=false', '-c', 'core.sparseCheckoutCone=false'];

    public function __construct(
        private LocalRepository $repository,
        private NameStatusParser $nameStatus,
        private HardenedGit $hardened = new HardenedGit(),
        private BinaryFiles $binaryFiles = new BinaryFiles(),
        private ?PullRequestHeadFetch $fetch = null,
        // Because a round that outlives the process needs its checkout in a folder that survives a restart; system temp when null.
        private ?string $keptDirectory = null,
        // Another number comes only from the tests, so none of them needs a change of megabytes.
        private int $mostBytesRead = self::MOST_BYTES_READ,
    ) {
    }

    public function change(ChangeId $id): Change
    {
        return $this->changeAt($id, $this->headOf($id));
    }

    // The change as it was at a given head, so a caller that checked that head reads it even when the branch moved on or was never fetched under the change's name.
    public function changeAt(ChangeId $id, CommitId $head): Change
    {
        return $this->readAt($id, $head, function (CommitId $tip, ReadAllowance $allowance) use ($id): Change {
            $patch = $this->patch($allowance->commits, $allowance);
            $shown = $this->named($patch, $allowance);

            return new Change($id, $allowance->commits, $this->diffOf($shown, $allowance), $tip);
        });
    }

    // With every changed page under docs/ whole in the patch, because the size's move check needs the headings and list items above a moved line however far away they stand; every other file keeps git's few lines, so one edit in a large file never loads all of it. With what main changed there too, because the check must tell a line carried from main from a moved one.
    public function changeWithWholeDocsAt(ChangeId $id, CommitId $head): WholeChange
    {
        return $this->readAt($id, $head, function (CommitId $tip, ReadAllowance $allowance) use ($id): WholeChange {
            $others = $this->withoutDocs($this->patch($allowance->commits, $allowance));
            $shown = $this->named($others, $allowance);
            $docs = $this->patch($allowance->commits, $allowance, ['--unified='.self::WHOLE_PAGE, '--', 'docs/']);
            $shown .= $this->named($docs, $allowance);
            $change = new Change($id, $allowance->commits, $this->diffOf($shown, $allowance), $tip);

            return new WholeChange($change, $this->mainsDocsPatch($allowance));
        });
    }

    // The commit changeAt() would diff the head from now, without the diff.
    public function mergeBaseAt(ChangeId $id, CommitId $head): CommitId
    {
        $this->fetchIfMissing($id, $head);

        return $this->mergeBase($head, $this->currentBaseTip($id, $head));
    }

    // Both the tip the clone reads now and the commit the forge named, because either can be the older one.
    public function holdsBaseAt(ChangeId $id, CommitId $head, CommitId $named): bool
    {
        $this->fetchIfMissing($id, $head);
        $tip = new CommitId($this->currentBaseTip($id, $head));

        return array_all([$tip, $named], fn (CommitId $commit): bool => $this->holds($head, $commit));
    }

    // Both commits again, as in holdsBaseAt(). A named commit the clone lacks fails git's read, because the clone then cannot tell what the base held at that moment.
    public function heldBaseWhen(HeldBaseWhen $asked): bool
    {
        $this->fetchIfMissing($asked->change, $asked->head);
        $there = [...$this->newestAt($asked->at, $this->currentBaseTip($asked->change, $asked->head)), ...$this->newestAt($asked->at, $asked->named->hash)];
        $held = array_all($there, fn (CommitId $commit): bool => $this->holds($asked->head, $commit));
        $this->refuseShallowHistory();

        return $held;
    }

    // Public, because the boot gate reads a head without a diff and must fetch it as changeAt() does, or a trusted head the clone lacks would crash its boot (#4724).
    public function bringHeadIn(ChangeId $id, CommitId $head): void
    {
        $this->fetchIfMissing($id, $head);
    }

    #[NoDiscard]
    public function hasHeadMoved(Change $change): bool
    {
        return !$this->headOf($change->id)->equals($change->commits->head);
    }

    // Trusted without a check, because a local branch is the owner's own and no other author can open one.
    #[NoDiscard]
    public function isAuthorTrusted(ChangeId $change, CommitId $head): bool
    {
        return true;
    }

    /**
     * @template T
     *
     * @param Closure(string): T $work
     *
     * @return T
     */
    // A detached worktree in a scratch directory, removed after the work, because what is read there must be the head's files whatever happens in the checkout meanwhile.
    #[NoDiscard]
    public function withSnapshotOf(CommitId $head, Closure $work): mixed
    {
        $snapshot = $this->addWorktree($head, self::SNAPSHOT_PREFIX);

        try {
            return $work($snapshot);
        } finally {
            $this->removeSnapshot($snapshot);
        }
    }

    /**
     * @template T
     *
     * @param Closure(string): T $work
     *
     * @return T
     */
    // The commit's tree written out with no .git, unlike a worktree, whose .git file leads back to the repository's refs, hooks and config, so what runs in the export has no way into them. --worktree-attributes, because git archive otherwise reads export-ignore and export-subst from the commit's own .gitattributes, so a commit could leave out or rewrite files; the hardened call's attribute source is the empty tree, so no attributes apply and every committed file keeps its committed bytes.
    #[NoDiscard]
    public function withExportOf(CommitId $commit, Closure $work): mixed
    {
        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir().'/'.self::EXPORT_PREFIX.bin2hex(random_bytes(8));
        $filesystem->mkdir($directory, 0o700);

        try {
            $this->exportInto($commit, $directory);

            return $work((string) realpath($directory));
        } finally {
            new ExportRemoval()->of($directory);
        }
    }

    // Absolute, because the repository may itself be a linked worktree whose Git folder lies elsewhere.
    public function gitCommonDirectory(): string
    {
        return rtrim($this->read(['rev-parse', '--path-format=absolute', '--git-common-dir']), "\n");
    }

    // Kept for a round that runs after the caller returns, because withSnapshotOf() removes the directory when its work ends; the caller removes it with removeSnapshot().
    #[NoDiscard]
    public function keepSnapshotOf(CommitId $head): string
    {
        if (null !== $this->keptDirectory) {
            new Filesystem()->mkdir($this->keptDirectory, 0o700);
        }

        return $this->addWorktree($head, self::KEPT_SNAPSHOT_PREFIX, $this->keptDirectory);
    }

    // Skips a snapshot already gone, because a stopped command removes it before the work returns.
    public function removeSnapshot(string $snapshot): void
    {
        if (is_dir($snapshot)) {
            $this->read(['worktree', 'remove', '--force', $snapshot]);
        }
    }

    public function headMoveSince(CommitId $earlier, Change $change): HeadMove
    {
        $head = $change->commits->head;

        if ($earlier->equals($head)) {
            return new HeadMove(HeadMoveKind::Unmoved, new Paths());
        }

        if (!$this->holds($head, $earlier)) {
            return new HeadMove(HeadMoveKind::Rewritten, new Paths());
        }

        // The base's tip as the change's read resolved it, because with several merge bases git picks one that may leave out a merged commit of the base; the merge base only for a change read without its tip.
        $kind = $this->isCleanMergeOfBase($earlier, $head, ($change->baseTip ?? $change->commits->base)->hash) ? HeadMoveKind::CleanMergeOfBase : HeadMoveKind::Commits;

        return new HeadMove($kind, $this->pathsBetween(new CommitRange($earlier, $head)));
    }

    public function fileAtHead(Change $change, string $path): FileContent
    {
        return $this->fileAt($change->commits->head, $path);
    }

    public function fileAt(CommitId $commit, string $path): FileContent
    {
        return FileContent::ofBytes($path, $commit, $this->blob($this->blobAt($commit, $path)));
    }

    // A regular file only, because a gitlink or a symbolic link at a page's path holds no page to read.
    public function holdsRegularFileAt(CommitId $commit, string $path): bool
    {
        $entry = $this->treeEntryAt($commit, $path);

        return null !== $entry && 'blob' === $entry['type'] && in_array($entry['mode'], ['100644', '100755'], true);
    }

    // The entry at the path, of any type (a file, a link, a folder or a gitlink), so a caller can tell a regular file from the rest by its mode.
    /**
     * @return array{mode: string, id: string}|null
     */
    public function entryAt(CommitId $commit, string $path): ?array
    {
        $entry = $this->treeEntryAt($commit, $path);

        return null === $entry ? null : ['mode' => $entry['mode'], 'id' => $entry['id']];
    }

    public function baseCommit(): CommitId
    {
        return $this->commitFrom($this->read(['show-ref', '--verify', '--hash', 'refs/heads/'.$this->repository->baseBranch]));
    }

    private function addWorktree(CommitId $head, string $prefix, ?string $parent = null): string
    {
        $directory = ($parent ?? sys_get_temp_dir()).'/'.$prefix.bin2hex(random_bytes(8));
        $this->read([...self::SNAPSHOT_AS_COMMITTED, 'worktree', 'add', '--detach', '--quiet', $directory, $head->hash]);

        // Resolved because a worker started elsewhere reads the stored path from its own working directory.
        $snapshot = realpath($directory);

        return false === $snapshot ? throw new ForgeReadFailed('git worktree add left no directory at '.$directory.'.') : $snapshot;
    }

    private function headOf(ChangeId $id): CommitId
    {
        // An exact ref only, so tags and revision expressions such as "feature~1" are not branches.
        $reference = 'refs/heads/'.$id->value;

        // No branch can carry an invalid name; --branch is not used because it expands shorthands such as "@{-1}".
        $format = $this->git(['check-ref-format', $reference]);
        if (self::REFERENCE_INVALID === $format->getExitCode()) {
            throw ChangeNotFound::named($id);
        }

        if (!$format->isSuccessful()) {
            throw new ForgeReadFailed(sprintf('git check-ref-format failed: %s', trim($format->getErrorOutput())));
        }

        if (self::REFERENCE_MISSING === $this->git(['show-ref', '--exists', $reference])->getExitCode()) {
            throw ChangeNotFound::named($id);
        }

        return $this->commitFrom($this->read(['show-ref', '--verify', '--hash', $reference]));
    }

    // Fetched in the same attempt, so a head the forge listed before the clone had it is reviewed now; one still missing is a wait for the head, never a failed change (#4724).
    private function fetchIfMissing(ChangeId $id, CommitId $head): void
    {
        if ($this->exists($head)) {
            return;
        }

        try {
            $this->fetch?->fetch($this->repository, $id);
        } catch (NetworkGitFailed|RepositoryAttributesRefused|ExceptionInterface $fetchFailure) {
            throw $this->notFetched($id, $head, $fetchFailure);
        }

        if (!$this->exists($head)) {
            throw $this->notFetched($id, $head);
        }
    }

    // Impure, because a fetch between two calls brings the commit in.
    /**
     * @phpstan-impure
     */
    private function exists(CommitId $commit): bool
    {
        return $this->git(['cat-file', '-e', $commit->hash.'^{commit}'])->isSuccessful();
    }

    private function notFetched(ChangeId $id, CommitId $head, ?Throwable $fetchFailure = null): ForgeReadFailed
    {
        return new ForgeReadFailed(sprintf('The head %s of change "%s" is not in the local repository.', $head->hash, $id->value), 0, new HeadNotFetched($head, $fetchFailure));
    }

    // Resolved to a commit once and kept with the change, because a fetch between the diff and the clean-merge check must not change the base they read; the commit the base fetch confirmed when there was one, because a concurrent fetch may move the tracking ref after that check (#4747).
    private function currentBaseTip(ChangeId $id, CommitId $head): string
    {
        return $this->bringBaseCurrent($id, $head) ?? $this->baseOf($id);
    }

    // Fetched before every diff, because the remote's base moves on while the clone stands still; a base that cannot be brought current is a wait like a head not fetched, so the head is tried again, counts no failure and is never reviewed against an old base.
    private function bringBaseCurrent(ChangeId $id, CommitId $head): ?string
    {
        try {
            return $this->fetch?->fetchBase($this->repository, $id);
        } catch (NetworkGitFailed|RepositoryAttributesRefused|ExceptionInterface|BaseNotCurrent $fetchFailure) {
            throw new ForgeReadFailed(sprintf('The base %s of change "%s" could not be brought current from the remote.', $this->repository->baseBranch, $id->value), 0, new HeadNotFetched($head, $fetchFailure));
        }
    }

    // The remote-tracking ref when the clone has one, also one an outside job fetches for an SSH origin; otherwise the local branch, as before any fetch.
    private function baseOf(ChangeId $id): string
    {
        $tracking = $this->fetch?->baseRefOf($this->repository, $id);
        $base = null !== $tracking && $this->git(['show-ref', '--verify', '--quiet', $tracking])->isSuccessful() ? $tracking : 'refs/heads/'.$this->repository->baseBranch;

        return $this->commitFrom($this->read(['rev-parse', '--verify', '--end-of-options', $base.'^{commit}']))->hash;
    }

    // Its existence first, because a commit rewritten and collected away, or one the clone never fetched, leaves no object behind, and the head then lacks it rather than the read failing.
    private function holds(CommitId $head, CommitId $commit): bool
    {
        return $this->exists($commit) && $this->isAncestor($commit->hash, $head->hash);
    }

    // First parents only, because a commit of a merged branch can be older than the merge that brought it into the base. Empty when the base had no commit yet, because a head then lacks nothing.
    /**
     * @return list<CommitId>
     */
    private function newestAt(DateTimeImmutable $at, string $tip): array
    {
        preg_match_all('/^[0-9a-f]+$/m', $this->read(['rev-list', '--first-parent', '--max-count=1', '--min-age='.$at->getTimestamp(), $tip, '--']), $newest);

        return array_map($this->commitFrom(...), $newest[0]);
    }

    // Because git lists a shallow boundary as parentless, so the walk to an earlier moment can end there without an error. Asked after the reads, so a cut made during them shows too.
    private function refuseShallowHistory(): void
    {
        if ('false' !== trim($this->read(['rev-parse', '--is-shallow-repository']))) {
            throw new ForgeReadFailed('the repository\'s history is shallow, so what the base held at an earlier moment cannot be told.');
        }
    }

    private function mergeBase(CommitId $head, string $base): CommitId
    {
        return $this->commitFrom($this->read(['merge-base', $base, $head->hash]));
    }

    /**
     * @param list<string> $narrowed
     */
    // Narrowed after the two commits, because a path given to git stands behind them; options may, too.
    private function patch(CommitRange $commits, ReadAllowance $allowance, array $narrowed = []): string
    {
        // Fixed prefixes, because diff.noprefix, diff.srcPrefix or diff.dstPrefix would change the headers the docs part of the diff is cut by.
        return $this->readWithin($allowance, 'the patch', [...self::QUOTED_NAMES, 'diff', '--full-index', '--src-prefix=a/', '--dst-prefix=b/', ...self::DIFF_OPTIONS, ...$this->range($commits), ...$narrowed]);
    }

    /**
     * @return list<string>
     */
    private function range(CommitRange $commits): array
    {
        return [$commits->base->hash, $commits->head->hash];
    }

    private function named(string $patch, ReadAllowance $allowance): string
    {
        return $this->binaryFiles->named($patch, fn (string $id): string => $this->readWithin($allowance, 'blob '.$id, ['cat-file', 'blob', $id]));
    }

    private function diffOf(string $patch, ReadAllowance $allowance): Diff
    {
        return new Diff($patch, $this->changedFiles($allowance->commits, $allowance));
    }

    /**
     * @template T
     *
     * @param Closure(CommitId, ReadAllowance): T $read
     *
     * @return T
     */
    private function readAt(ChangeId $id, CommitId $head, Closure $read): mixed
    {
        $this->fetchIfMissing($id, $head);
        $tip = $this->currentBaseTip($id, $head);

        return $read(new CommitId($tip), $this->allowanceFor(new CommitRange($this->mergeBase($head, $tip), $head)));
    }

    private function allowanceFor(CommitRange $commits): ReadAllowance
    {
        return new ReadAllowance($commits, $this->mostBytesRead);
    }

    private function withoutDocs(string $patch): string
    {
        $files = preg_split('/^(?=diff --git )/m', $patch, -1, PREG_SPLIT_NO_EMPTY);

        if (false === $files) {
            throw new ForgeReadFailed('The change\'s patch could not be split into its files.');
        }

        return implode('', array_filter($files, static fn (string $file): bool => 1 !== preg_match('#^diff --git "?a/docs/#', $file)));
    }

    // Up to the merge base and not to main's tip, because a recorded size holds as long as the head and its merge base stay the same; empty without a merge of main, because the branch then left at the merge base.
    private function mainsDocsPatch(ReadAllowance $allowance): string
    {
        return $this->patch(new CommitRange($this->whereTheBranchLeft($allowance), $allowance->commits->base), $allowance, ['--unified=0', '--', 'docs/']);
    }

    // The oldest such commit, because an older merge of main can have carried an edit as well as the newest; from the edge of the head's own commits, because the order of a merge's parents does not tell which side is main.
    private function whereTheBranchLeft(ReadAllowance $allowance): CommitId
    {
        [$base, $head] = $this->range($allowance->commits);
        preg_match_all('/^-([0-9a-f]+)$/m', $this->readWithin($allowance, 'the own commits', ['rev-list', '--boundary', $head, '--not', $base, '--']), $edge);

        // With the merge base, because a head without a commit of its own has no edge; it changes no other answer, because every edge is an ancestor of it.
        return $this->commitFrom($this->readWithin($allowance, 'the commit where the branch left its base', ['merge-base', '--octopus', $base, ...$edge[1]]));
    }

    private function changedFiles(CommitRange $commits, ReadAllowance $allowance): ChangedFiles
    {
        $files = $this->nameStatus->parse($this->readWithin($allowance, 'the list of files', ['diff', '--name-status', '-z', ...self::DIFF_OPTIONS, ...$this->range($commits)]));

        // Because -z gives each path's raw bytes while every path reaches prompts and payloads that must be UTF-8; an escaped path could be the valid name of another file, so it is refused.
        foreach ($files as $file) {
            if (!mb_check_encoding($file->path, 'UTF-8')) {
                throw new ForgeReadFailed(sprintf('git listed a changed path that is not valid UTF-8: %s.', $this->binaryFiles->escaped($file->path)));
            }
        }

        return $files;
    }

    private function isAncestor(string $ancestor, string $descendant): bool
    {
        $process = $this->git(['merge-base', '--is-ancestor', $ancestor, $descendant]);

        return match ($process->getExitCode()) {
            0 => true,
            self::NOT_AN_ANCESTOR => false,
            default => throw new ForgeReadFailed(sprintf('git merge-base failed: %s', trim($process->getErrorOutput()))),
        };
    }

    private function isCleanMergeOfBase(CommitId $earlier, CommitId $head, string $base): bool
    {
        $parents = explode(' ', trim($this->read(['rev-list', '--parents', '--max-count=1', $head->hash])));

        if (3 !== count($parents) || $parents[1] !== $earlier->hash || !$this->isAncestor($parents[2], $base)) {
            return false;
        }

        // Clean means the head holds exactly what git merges by itself, so neither a conflict resolution nor an edit hidden in the merge keeps a verdict.
        $merged = $this->git(['-c', 'core.attributesFile='.self::BUILTIN_MERGE_ATTRIBUTES, 'merge-tree', '--write-tree', '--no-messages', $earlier->hash, $parents[2]]);

        return $merged->isSuccessful() && trim($merged->getOutput()) === trim($this->read(['rev-parse', $head->hash.'^{tree}']));
    }

    private function pathsBetween(CommitRange $commits): Paths
    {
        return new Paths(...array_map(static fn (ChangedFile $file): string => $file->path, [...$this->changedFiles($commits, $this->allowanceFor($commits))]));
    }

    // The blob id of the file, because the content read of a binary file names only its size and so cannot tell two of them apart.
    private function blobAt(CommitId $head, string $path): string
    {
        $entry = $this->treeEntryAt($head, $path);

        return null !== $entry && 'blob' === $entry['type'] ? $entry['id'] : throw FileNotFoundAtHead::at($path, $head);
    }

    // The one ls-tree entry at exactly this path; ls-tree lists nothing for a missing path but fails when the commit cannot be read, which keeps the two apart.
    /**
     * @return array{mode: string, type: string, id: string}|null
     */
    private function treeEntryAt(CommitId $commit, string $path): ?array
    {
        $entries = explode("\0", $this->read(['ls-tree', '-z', '--full-tree', $commit->hash, '--', $path]));

        foreach ($entries as $entry) {
            if (1 === preg_match('/^(\d{6}) ([a-z]+) ([0-9a-f]{40}|[0-9a-f]{64})\t(.*)$/s', $entry, $match) && $match[4] === $path) {
                return ['mode' => $match[1], 'type' => $match[2], 'id' => $match[3]];
            }
        }

        return null;
    }

    private function blob(string $id): string
    {
        return $this->read(['cat-file', 'blob', $id]);
    }

    private function commitFrom(string $output): CommitId
    {
        try {
            return new CommitId(trim($output));
        } catch (CommitIdMalformed $invalid) {
            throw new ForgeReadFailed('git printed something other than a commit hash.', $invalid->getCode(), previous: $invalid);
        }
    }

    // For what a pull request's author can make as large as they like; Symfony's Process would hold git's whole output however large it is (upstream/process-iterator-unbounded-pieces/REPORT.md). The failure names the change's commits, for a blob too, because git says nothing when its time runs out, two changes can share a blob, and the same message for both would count as one failure of the whole install.
    /**
     * @param list<string> $arguments
     */
    private function readWithin(ReadAllowance $allowance, string $what, array $arguments): string
    {
        return $this->running($arguments, function (GitCall $call) use ($allowance, $what, $arguments): string {
            $filesystem = new Filesystem();
            $errors = $filesystem->tempnam(sys_get_temp_dir(), self::ERRORS_PREFIX);

            try {
                $text = new GitStream(self::TIMEOUT_SECONDS, $errors)->read($call, '', $allowance->textOf(...));
                $said = trim((string) file_get_contents($errors, length: self::MOST_ERROR_BYTES));

                return $text ?? throw new ForgeReadFailed(sprintf('git %s failed or took more than %d seconds on %s of the change from %s: %s', $this->commandOf($arguments), self::TIMEOUT_SECONDS, $what, implode(' to ', $this->range($allowance->commits)), $said));
            } finally {
                $filesystem->remove($errors);
            }
        });
    }

    /**
     * @param list<string> $arguments
     */
    // The -c settings in front are skipped, so a failure names the git command rather than "-c".
    private function commandOf(array $arguments): string
    {
        $position = 0;
        while ('-c' === ($arguments[$position] ?? null)) {
            $position += 2;
        }

        return $arguments[$position] ?? '';
    }

    // The hardened call is made in here too, because it asks git a question of its own first, which can fail to run like the call itself.
    /**
     * @template T
     *
     * @param list<string>        $arguments
     * @param Closure(GitCall): T $run
     *
     * @return T
     */
    private function running(array $arguments, Closure $run): mixed
    {
        try {
            return $run($this->hardened->call($this->repository->path, ...$arguments));
        } catch (RepositoryAttributesRefused $refused) {
            throw new ForgeReadFailed($refused->getMessage(), $refused->getCode(), previous: $refused);
        } catch (ExceptionInterface|IOException $failure) {
            throw new ForgeReadFailed(sprintf('git %s did not run: %s', $this->commandOf($arguments), $failure->getMessage()), $failure->getCode(), previous: $failure);
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function read(array $arguments): string
    {
        $process = $this->git($arguments);

        if (!$process->isSuccessful()) {
            throw new ForgeReadFailed(sprintf('git %s failed: %s', $this->commandOf($arguments), trim($process->getErrorOutput())));
        }

        return $process->getOutput();
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments): Process
    {
        // An argument with a NUL byte cannot reach git, because PHP refuses to start the process with it.
        if ([] !== array_filter($arguments, static fn (string $argument): bool => str_contains($argument, "\0"))) {
            throw new ForgeReadFailed(sprintf('git %s was given an argument with a NUL byte.', $this->commandOf($arguments)));
        }

        return $this->running($arguments, static function (GitCall $call): Process {
            $process = new Process([...$call->command], $call->directory, [...$call->environment], timeout: self::TIMEOUT_SECONDS);
            $process->run();

            return $process;
        });
    }

    // The archive in a folder of its own with the export's mode, so no other user can read it or plant a link at its name before git writes it.
    private function exportInto(CommitId $commit, string $directory): void
    {
        $archives = $directory.'-archive';

        // Native, because it fails on a path that already exists, where Symfony's would take over a folder or link someone else made.
        if (!@mkdir($archives, 0o700)) {
            throw new ForgeReadFailed('The folder for the commit\'s archive could not be made: '.$archives);
        }

        try {
            $this->read([...self::SNAPSHOT_AS_COMMITTED, 'archive', '--worktree-attributes', '--format=tar', '--output='.$archives.'/commit.tar', $commit->hash]);
            $this->extract($archives.'/commit.tar', $directory);
        } finally {
            new Filesystem()->remove($archives);
        }
    }

    // Without the archive's owners, because they name the committer's machine rather than the install's user. From the file git wrote beside the export, so PHP never holds the archive, which can be as large as the commit.
    private function extract(string $archive, string $directory): void
    {
        $tar = new Process(['tar', '--extract', '--no-same-owner', '--file='.$archive, '--directory='.$directory], timeout: self::TIMEOUT_SECONDS);
        $tar->run();

        if (!$tar->isSuccessful()) {
            throw new ForgeReadFailed('tar could not extract the commit\'s archive: '.trim($tar->getErrorOutput()));
        }
    }
}
