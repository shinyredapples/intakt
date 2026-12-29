<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use JsonException;
use Override;

// Through the same REST calls as the split parts, because a pull request is an issue to GitHub's write path and both answers are checked the same way.
final readonly class GitHubCiStartNudges implements CiStartNudges
{
    public function __construct(
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function stateOf(string $project, ChangeId $change): BranchChangeState
    {
        return $this->addressIn($project, $change)->stateIn($this->pullOf($project, $change));
    }

    // Read without following a redirect, because what answers there is not the pull request asked for. Not checked yet, so the caller reads the state first, which refuses an answer about another pull request.
    /**
     * @return array<mixed>
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    public function pullOf(string $project, ChangeId $change): array
    {
        return $this->decoded($this->calls->readInPlace($this->pathOf($project, $this->addressIn($project, $change)->number), [])->body);
    }

    // Without the check against the project's repository, because a verdict goes to the pull request its round names, as the post that follows it does. One read for the state and the head, so a caller that needs both sees one moment of the pull request.
    /**
     * @return array<mixed>
     *
     * @throws ForgeReadFailed
     */
    public function pullAt(PullRequestAddress $address): array
    {
        return $this->decoded($this->calls->readInPlace($address->pullRequestPath(), [])->body);
    }

    // Closed and reopened, because GitHub sends a reopened event that starts the pull request's workflows, and nothing else of the pull request changes. The reopen is sent also when the close failed, because GitHub may have closed it anyway, and a pull request left closed would never be reviewed.
    #[Override]
    public function nudge(string $project, ChangeId $change): void
    {
        $number = $this->addressIn($project, $change)->number;
        try {
            $this->moveTo($project, $number, 'closed');
        } finally {
            $this->moveTo($project, $number, 'open');
        }
    }

    // Only a pull request of the project's own repository, because the token must not act on another repository however the change's address is spelled.
    /**
     * @throws ChangeNotFound
     */
    private function addressIn(string $project, ChangeId $change): PullRequestAddress
    {
        $address = PullRequestAddress::of($change);

        return $address->isIn($this->repositories->addressOf($project)) ? $address : throw ChangeNotFound::named($change);
    }

    private function pathOf(string $project, int $number): string
    {
        return $this->repositories->addressOf($project)->path().'/pulls/'.$number;
    }

    /**
     * @return array<mixed>
     *
     * @throws ForgeReadFailed
     */
    private function decoded(string $answer): array
    {
        try {
            $pull = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered the read of a pull request with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `[]` decodes to the same empty array as `{}`, so only the answer's first character tells a pull request from a list.
        return is_array($pull) && str_starts_with(ltrim($answer), '{') ? $pull : throw new ForgeReadFailed('GitHub answered the read of a pull request with something other than a pull request.');
    }

    /**
     * @throws ForgeWriteFailed
     */
    private function moveTo(string $project, int $number, string $state): void
    {
        $moved = $this->calls->written('PATCH', $this->pathOf($project, $number), ['state' => $state]);

        // Checked, because an answer that does not show the pull request in its new state says nothing about whether GitHub moved it.
        if ($number !== ($moved['number'] ?? null) || $state !== ($moved['state'] ?? null)) {
            throw new ForgeWriteFailed(sprintf('GitHub answered the nudge of pull request #%d without it %s.', $number, $state));
        }
    }
}
