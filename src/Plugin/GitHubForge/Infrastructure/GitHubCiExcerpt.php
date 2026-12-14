<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\MirrorFolders;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;
use Intakt\Plugin\GitHubForge\Domain\CiRunRevisions;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;
use JsonException;

// The log is asked for only after the workflow scan cleared the run, because a risky workflow can make its job print whatever the job can reach.
final readonly class GitHubCiExcerpt
{
    public function __construct(
        private WatchedRepositories $repositories,
        private MirrorFolders $mirrors,
        private PartIssueCalls $calls,
        private CiExcerptEligibility $eligibility,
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
        if (null === $first) {
            return null;
        }

        // The count goes back alone on any failed read, because an excerpt is optional and a log that cannot be read must not hold back the send-back.
        try {
            if (!$this->runIsCleared($project, $change, $first['run'])) {
                return null;
            }

            $job = $first['jobs'][0];
            $excerpt = $this->selection->of($job, $this->logs->linesOf($this->repositories->addressOf($project), $this->idOf($job)));
        } catch (ChangeNotFound|ForgeReadFailed|ForgeRateLimited) {
            return null;
        }

        return $excerpt instanceof FailedStepExcerpt ? $this->redacted($excerpt) : null;
    }

    /**
     * @param array<mixed> $run
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    private function runIsCleared(string $project, ChangeId $change, array $run): bool
    {
        $mirror = $this->mirrors->mirrorOf($project);
        if (null === $mirror) {
            return false;
        }

        $revisions = $this->revisionsOf(PullRequestAddress::of($change), $run);

        return $revisions instanceof CiRunRevisions && $this->eligibility->allowsAnExcerptOfRun($mirror, $revisions);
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

    // Colour codes taken out first, because one inside a private key's begin line hides it from redaction, which then lets the key's body through.
    private function redacted(FailedStepExcerpt $excerpt): ?RedactedCiExcerpt
    {
        $step = preg_replace(StepLineSelection::ANSI_ESCAPE, '', $excerpt->step);
        $lines = preg_replace(StepLineSelection::ANSI_ESCAPE, '', implode("\n", $excerpt->lines));

        // Joined as one text, because redaction finds a private key block from its begin line to its end line or the end of the text.
        return null === $step || null === $lines ? null : new RedactedCiExcerpt($this->redactor->redact($step), $this->redactor->redact($lines));
    }
}
