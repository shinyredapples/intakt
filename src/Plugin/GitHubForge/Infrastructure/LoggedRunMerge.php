<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\LogCommitIds;
use SensitiveParameter;

// The merge a job checked out, taken from its own log, because the pull request's merge now may differ from the one that ran, and a log naming any other merge of the head was not produced by what the scan read.
final readonly class LoggedRunMerge
{
    // Each named commit costs git calls, so a log naming more is refused instead of read at length.
    public const int MOST_COMMIT_IDS = 100;

    public function __construct(
        private LogStamps $stamps,
        private MirrorCommits $commits,
    ) {
    }

    /**
     * @param list<string> $lines
     *
     * @throws ForgeReadFailed
     */
    public function idsIn(#[SensitiveParameter] array $lines): LogCommitIds
    {
        // Without GitHub's own stamp, whose fraction of a second is seven digits and would read as an abbreviation on every line.
        return LogCommitIds::in(array_map(fn (string $line): string => $this->stamps->lineOf($line)[1], $lines));
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    public function of(string $mirror, LogCommitIds $named, CommitId $head): ?string
    {
        if (count($named->ids) > self::MOST_COMMIT_IDS) {
            return null;
        }

        $resolved = $this->resolved($mirror, $named);
        $merges = array_values(array_filter(array_unique(array_filter($resolved)), fn (string $commit): bool => $this->isAMergeOf($mirror, $commit, $head)));
        if (1 !== count($merges)) {
            return null;
        }

        // An ID git cannot resolve passes only as an abbreviation of that merge, since anything else may name a commit the mirror does not hold.
        return array_all(array_keys(array_filter($resolved, static fn (?string $commit): bool => null === $commit)), static fn (int|string $id): bool => str_starts_with($merges[0], (string) $id)) ? $merges[0] : null;
    }

    /**
     * @return array<string, ?string>
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function resolved(string $mirror, LogCommitIds $named): array
    {
        $resolved = [];
        foreach ($named->ids as $id) {
            $resolved[$id] = $this->commits->onlyCommitNamed($mirror, $id);
        }

        return $resolved;
    }

    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function isAMergeOf(string $mirror, string $commit, CommitId $head): bool
    {
        $parents = $this->commits->parentsOf($mirror, $commit);

        return count($parents) > 1 && in_array($head->hash, $parents, true);
    }
}
