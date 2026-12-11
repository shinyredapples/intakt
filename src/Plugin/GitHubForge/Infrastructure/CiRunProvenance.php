<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\CiRunRevisions;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use JsonException;

// GitHub's run answer names no merge commit, so the pull request's merge stands in only when its parents are the run's base and head, it was written before the run was created, and its workflows are the ones both parents hold.
final readonly class CiRunProvenance
{
    public function __construct(
        private PartIssueCalls $calls,
        private BuildCheckout $checkouts,
        private CiExcerptEligibility $eligibility,
        private MirrorCommits $commits,
        private MirrorWorkflows $workflows,
        private GitHubMoments $moments,
    ) {
    }

    public function provesTheScanCovers(FailedRunJob $failed): bool
    {
        try {
            $revisions = new CiRunRevisions($this->text($failed->run, 'head_sha'), $this->baseOf($failed), $this->mergeOf($failed));
            $mirror = $this->checkouts->mirrorOf($failed->project);

            return $this->eligibility->allowsAnExcerptOfRun($mirror, $revisions)
                && $this->mergeWasWrittenBeforeTheRun($mirror, $revisions, $failed->run)
                && $this->everyMergeOfTheParentsHoldsTheScannedWorkflows($mirror, $revisions);
        } catch (ForgeReadFailed|ForgeRateLimited|BuildCheckoutFailed|CommitIdMalformed|CommitNotRead|RepositoryAttributesRefused) {
            return false;
        }
    }

    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    private function text(array $entry, string $key): string
    {
        $value = $entry[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : throw new ForgeReadFailed(sprintf('GitHub answered without "%s".', $key));
    }

    // The base the run lists for this pull request, not the pull request's base now, because main may have moved since the run.
    /**
     * @throws ForgeReadFailed
     */
    private function baseOf(FailedRunJob $failed): string
    {
        $base = $this->listedPullRequest($failed)['base'] ?? null;

        return $this->text(is_array($base) ? $base : [], 'sha');
    }

    /**
     * @return array<mixed>
     *
     * @throws ForgeReadFailed
     */
    private function listedPullRequest(FailedRunJob $failed): array
    {
        $pulls = $failed->run['pull_requests'] ?? null;
        $listed = array_find(is_array($pulls) ? $pulls : [], static fn (mixed $pull): bool => is_array($pull) && $failed->pullRequest === ($pull['number'] ?? null));

        return is_array($listed) ? $listed : throw new ForgeReadFailed('GitHub listed the run without this pull request.');
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function mergeOf(FailedRunJob $failed): string
    {
        $read = $this->calls->read($failed->repository->path().'/pulls/'.$failed->pullRequest, []);

        try {
            $answer = json_decode($read->body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered a pull request read with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        return $this->text(is_array($answer) ? $answer : [], 'merge_commit_sha');
    }

    // GitHub writes a new merge when the base moves and a rerun keeps its run's creation, so a merge written later is not the one the run checked out.
    /**
     * @param array<mixed> $run
     *
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     * @throws ForgeReadFailed
     */
    private function mergeWasWrittenBeforeTheRun(string $mirror, CiRunRevisions $revisions, array $run): bool
    {
        return $this->commits->committedAt($mirror, new CommitId($revisions->merge)) <= $this->moments->parse($this->text($run, 'created_at'))->getTimestamp();
    }

    // Two merges of the same parents in the same second can still hold different trees, so the run's own merge stays unknown; a merge leaves a folder both parents hold as it is, so whichever merge ran, it held the workflows scanned here.
    /**
     * @throws CommitNotRead
     * @throws RepositoryAttributesRefused
     */
    private function everyMergeOfTheParentsHoldsTheScannedWorkflows(string $mirror, CiRunRevisions $revisions): bool
    {
        return $this->workflows->holdTheSameFolder($mirror, $revisions->base, $revisions->head, $revisions->merge);
    }
}
