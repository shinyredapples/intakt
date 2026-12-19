<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\ChangedFile;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangedFilesBetween;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

// The files both the head and main changed since they parted, because a forge reports that a pull request conflicts but names no file, and a conflict can only lie in a file both sides changed.
final readonly class ConflictingFiles
{
    /**
     * @param iterable<ProjectForgeBranches> $forges
     */
    public function __construct(
        #[AutowireIterator(ProjectForgeBranches::class)]
        private iterable $forges,
        private ChangedFilesBetween $files,
    ) {
    }

    // Null when main or either side's list cannot be read whole, because a cut-off list would name too few files.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(ReviewLaneHead $conflicting): ?ComparedFiles
    {
        $main = $this->mainOf($conflicting->project);
        if (!$main instanceof ForgeBranch) {
            return null;
        }

        $ours = $this->pathsOf($conflicting->project, new CommitRange($main->head, $conflicting->commitId()));
        $theirs = null === $ours ? null : $this->pathsOf($conflicting->project, new CommitRange($conflicting->commitId(), $main->head));

        return null === $ours || null === $theirs ? null : new ComparedFiles($main->head, array_values(array_intersect($ours, $theirs)));
    }

    // Read again right before a notice posts, because a main that moved during the comparison may share other files with the head.
    /**
     * @throws ForgeReadFailed
     */
    public function isMainStillAt(string $project, CommitId $compared): bool
    {
        return $this->mainOf($project)?->head->hash === $compared->hash;
    }

    /**
     * @throws ForgeReadFailed
     */
    private function mainOf(string $project): ?ForgeBranch
    {
        foreach ($this->forges as $forge) {
            $branches = $forge->of($project);

            if (null !== $branches) {
                return array_find($branches->branches(), static fn (ForgeBranch $branch): bool => $branch->isDefault);
            }
        }

        return null;
    }

    /**
     * @return list<string>|null
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function pathsOf(string $project, CommitRange $commits): ?array
    {
        $files = $this->files->changedFilesBetween($project, $commits);

        return $files instanceof ChangedFiles ? array_values(array_unique(array_map(static fn (ChangedFile $file): string => $file->path, iterator_to_array($files, false)))) : null;
    }
}
