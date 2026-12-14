<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ComparedPaths;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Override;

final readonly class GitHubComparedPaths implements ComparedPaths
{
    // GitHub lists at most 300 files of a comparison, so a list that long may be cut off and a missing lock file would read as unchanged.
    private const int FILES_CAP = 300;

    public function __construct(
        private GitHubBranchCalls $calls,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function changedSince(string $project, CommitId $base, CommitId $head): Paths
    {
        $repository = $this->repositories->addressOf($project);
        $comparison = $this->calls->object($repository->path().'/compare/'.$base->hash.'...'.$head->hash);
        $files = $comparison['files'] ?? null;

        if (!is_array($files) || !array_is_list($files) || count($files) >= self::FILES_CAP) {
            throw new ForgeReadFailed(sprintf('GitHub listed the files of a comparison incompletely (%d files or more, or no file list).', self::FILES_CAP));
        }

        return new Paths(...array_merge([], ...array_map($this->pathsOf(...), $files)));
    }

    #[Override]
    public function differingBetween(string $project, CommitRange $commits, Paths $paths): Paths
    {
        $repository = $this->repositories->addressOf($project);

        return new Paths(...array_values(array_filter(
            iterator_to_array($paths, false),
            fn (string $path): bool => $this->blobOf($repository, $path, $commits->base) !== $this->blobOf($repository, $path, $commits->head),
        )));
    }

    // The blob's hash names its content, so two commits holding the same bytes at a path answer the same hash.
    private function blobOf(RepositoryAddress $repository, string $path, CommitId $commit): ?string
    {
        $segments = array_map(rawurlencode(...), explode('/', $path));
        $entry = $this->calls->objectIfFound($repository->path().'/contents/'.implode('/', $segments), ['ref' => $commit->hash]);

        return null === $entry ? null : $this->calls->text($entry, 'sha');
    }

    /**
     * @return list<string>
     */
    private function pathsOf(mixed $file): array
    {
        $entry = is_array($file) ? $file : throw new ForgeReadFailed('GitHub listed a compared file that is not an object.');
        $path = $this->calls->text($entry, 'filename');
        $previous = $entry['previous_filename'] ?? null;

        // Both sides of a rename, so a lock file moved away counts as changed too.
        return is_string($previous) && '' !== $previous ? [$previous, $path] : [$path];
    }
}
