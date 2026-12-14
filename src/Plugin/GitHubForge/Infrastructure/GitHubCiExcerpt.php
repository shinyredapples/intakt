<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\MirrorFolders;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;
use Intakt\Plugin\GitHubForge\Domain\CiRunRevisions;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;
use JsonException;
use Symfony\Component\Process\Process;

// The log is asked for only after the workflow scan cleared the run, because a risky workflow can make its job print whatever the job can reach.
final readonly class GitHubCiExcerpt
{
    // Bounds the IDs one git call is asked about, because a log can name thousands; past it the count goes back alone.
    public const int MOST_NAMED_COMMITS = 1000;

    public function __construct(
        private WatchedRepositories $repositories,
        private MirrorFolders $mirrors,
        private PartIssueCalls $calls,
        private CiExcerptEligibility $eligibility,
        private MirrorCommits $commits,
        private GitHubJobLogs $logs,
        private CiLogExcerpt $selection,
        private Redactor $redactor,
    ) {
    }

    /**
     * @param list<array{run: array<mixed>, jobs: list<array<mixed>>}> $failed
     */
    public function ofFirstFailedJob(string $project, ChangeId $change, array $failed): ?RedactedCiExcerpt
    {
        $first = array_find($failed, static fn (array $entry): bool => [] !== $entry['jobs']);
        $mirror = $this->mirrors->mirrorOf($project);
        if (null === $first || null === $mirror) {
            return null;
        }

        $named = new LogCommitIds();
        // The count goes back alone on any failed read, because an excerpt is optional and a log that cannot be read must not hold back the send-back.
        try {
            $revisions = $this->revisionsOf(PullRequestAddress::of($change), $first['run']);
            if (!$revisions instanceof CiRunRevisions || !$this->eligibility->allowsAnExcerptOfRun($mirror, $revisions)) {
                return null;
            }

            $job = $first['jobs'][0];
            $excerpt = $this->selection->of($job, $named->passing($this->logs->linesOf($this->repositories->addressOf($project), $this->idOf($job))));
        } catch (ChangeNotFound|ForgeReadFailed|ForgeRateLimited) {
            return null;
        }

        return $excerpt instanceof FailedStepExcerpt && !$this->namesAnotherMerge($mirror, $revisions, $named->ids()) ? $this->redacted($excerpt) : null;
    }

    // The base from the run's own entry for this pull request, so a base that moved since the run gives another merge, whose parents then refuse.
    /**
     * @param array<mixed> $run
     *
     * @throws ForgeReadFailed
     */
    private function revisionsOf(PullRequestAddress $pull, array $run): ?CiRunRevisions
    {
        $head = $run['head_sha'] ?? null;
        $base = $this->baseOf($pull, $run);
        $merge = $this->mergeOf($pull);

        return is_string($head) && null !== $base && null !== $merge ? new CiRunRevisions($head, $base, $merge) : null;
    }

    /**
     * @param array<mixed> $run
     */
    private function baseOf(PullRequestAddress $pull, array $run): ?string
    {
        $pulls = is_array($run['pull_requests'] ?? null) ? $run['pull_requests'] : [];
        $entry = array_find($pulls, static fn (mixed $listed): bool => is_array($listed) && $pull->number === ($listed['number'] ?? null));
        $base = is_array($entry) && is_array($entry['base'] ?? null) ? ($entry['base']['sha'] ?? null) : null;

        return is_string($base) ? $base : null;
    }

    // GitHub's current test merge is enough, because the eligibility check accepts it only when its parents are the run's own base and head.
    /**
     * @throws ForgeReadFailed
     */
    private function mergeOf(PullRequestAddress $pull): ?string
    {
        try {
            $answer = json_decode($this->calls->read($pull->pullRequestPath(), [])->body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $merge = is_array($answer) && $pull->number === ($answer['number'] ?? null) ? ($answer['merge_commit_sha'] ?? null) : null;

        return is_string($merge) ? $merge : null;
    }

    // Zero for a job without an integer ID, because the log read refuses an ID below 1 before any request.
    /**
     * @param array<mixed> $job
     */
    private function idOf(array $job): int
    {
        $id = $job['id'] ?? null;

        return is_int($id) ? $id : 0;
    }

    // The scan cleared one merge of the run's base and head, so a log that names another one may come from workflows the scan never read.
    /**
     * @param list<string>|null $ids
     */
    private function namesAnotherMerge(string $mirror, CiRunRevisions $run, ?array $ids): bool
    {
        $known = [$run->head, $run->base, $run->merge];
        $others = null === $ids ? null : array_values(array_filter($ids, static fn (string $id): bool => !array_any($known, static fn (string $full): bool => str_starts_with($full, $id))));
        if (null === $others || self::MOST_NAMED_COMMITS < count($others)) {
            return true;
        }
        if ([] === $others) {
            return false;
        }

        $listed = $this->commitsWithParents($mirror, $others);
        $parents = sprintf(' %s %s', $run->base, $run->head);

        return null === $listed || array_any($listed, static fn (string $commit): bool => str_ends_with($commit, $parents) && $run->merge.$parents !== $commit);
    }

    // Every ID must resolve to exactly one commit, because a merge the mirror does not hold, or an ID shared with another object, can still be the merge that ran.
    /**
     * @param non-empty-list<string> $ids
     *
     * @return list<string>|null
     */
    private function commitsWithParents(string $mirror, array $ids): ?array
    {
        try {
            $mirror = $this->commits->absolute($mirror);
            $resolved = $this->commits->run($mirror, ['rev-parse', '--end-of-options', ...$ids, '--']);
            $full = array_values(array_filter(explode("\n", trim($resolved->getOutput())), static fn (string $line): bool => '--' !== $line));
            if (!$this->answered($resolved) || count($full) !== count($ids)) {
                return null;
            }

            // Asked as commits, because the resolved ID can name a tree or a blob, which rev-list would otherwise pass over in silence.
            $listed = $this->commits->run($mirror, ['rev-list', '--no-walk', '--parents', '--end-of-options', ...array_map(static fn (string $id): string => $id.'^{commit}', $full), '--']);
        } catch (CommitNotRead|RepositoryAttributesRefused) {
            return null;
        }

        return $this->answered($listed) ? explode("\n", trim($listed->getOutput())) : null;
    }

    // Any complaint refuses, because git can report an ambiguous abbreviated ID with only an error line, and that ID can be the other merge.
    private function answered(Process $git): bool
    {
        return $git->isSuccessful() && '' === trim($git->getErrorOutput());
    }

    // Terminal controls taken out first, because an escape or a control byte inside a private key's begin or end line hides it from redaction, which then lets the key's body through.
    private function redacted(FailedStepExcerpt $excerpt): ?RedactedCiExcerpt
    {
        $raw = implode("\n", $excerpt->lines);
        $step = preg_replace(StepLineSelection::TERMINAL_CONTROL, '', $excerpt->step);
        $lines = preg_replace(StepLineSelection::TERMINAL_CONTROL, '', $raw);
        if (null === $step || null === $lines) {
            return null;
        }

        // Joined as one text, because redaction finds a private key block from its begin line to its end line or the end of the text.
        $redacted = $this->redactor->redact($lines);

        // Withheld while a key's label is left, or was lost inside a string sequence, because redaction then missed a block: a control sequence ate part of its begin line, or an end line took the dashes the next begin line shares.
        return str_contains($redacted, PrivateKeyBlock::LABEL) || substr_count($raw, PrivateKeyBlock::LABEL) > substr_count($lines, PrivateKeyBlock::LABEL)
            ? null
            : new RedactedCiExcerpt($this->redactor->redact($step), $redacted);
    }
}
