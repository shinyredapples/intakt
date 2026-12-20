<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Plugin\Forge\Contract\BranchTip;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\LandingPullRequest;
use Intakt\Plugin\Forge\Contract\LandingReads;
use Intakt\Plugin\Forge\Contract\LandingTask;
use JsonException;
use Override;

// Each answer is checked against what was asked, because an answer for another pull request, issue or branch must fail the landing, never pass it.
final readonly class GitHubLandingReads implements LandingReads
{
    public function __construct(
        private PartIssueCalls $calls,
        private GitHubCiStartNudges $pulls,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
    ) {
    }

    #[Override]
    public function pullRequestOf(string $project, ChangeId $change): LandingPullRequest
    {
        $address = PullRequestAddress::of($change);
        if (!$address->isIn($this->repositories->addressOf($project))) {
            throw ChangeNotFound::named($change);
        }

        $pull = $this->pulls->pullAt($address);

        return new LandingPullRequest($address->stateIn($pull), $this->commitIn($pull, 'head'), $this->textIn($pull, 'base', 'ref'), $this->updatedAtOf($pull), $this->labelsOf($pull));
    }

    // GitHub answers a pull request on the issues path too, so an answer that is one is not the task asked for.
    #[Override]
    public function taskOf(string $project, int $number): LandingTask
    {
        $issue = $this->objectAt($this->repositories->addressOf($project)->path().'/issues/'.$number);
        if ($number !== ($issue['number'] ?? null) || array_key_exists('pull_request', $issue)) {
            throw new ForgeReadFailed(sprintf('GitHub answered the read of issue #%d with something else.', $number));
        }

        $open = match ($issue['state'] ?? null) {
            'open' => true,
            'closed' => false,
            default => throw new ForgeReadFailed(sprintf('GitHub answered the read of issue #%d without a known state.', $number)),
        };

        return new LandingTask($open, $this->updatedAtOf($issue), $this->labelsOf($issue));
    }

    #[Override]
    public function mainOf(string $project): BranchTip
    {
        $repository = $this->repositories->addressOf($project)->path();
        $name = $this->textIn($this->objectAt($repository), 'default_branch');
        $branch = $this->objectAt($repository.'/branches/'.implode('/', array_map(rawurlencode(...), explode('/', $name))));

        if ($name !== ($branch['name'] ?? null)) {
            throw new ForgeReadFailed(sprintf('GitHub answered the read of branch %s with another branch.', $name));
        }

        return new BranchTip($name, $this->commitIn($branch, 'commit'));
    }

    // Read in place, because what answers after a redirect is not the item asked for.
    /**
     * @return array<mixed>
     *
     * @throws ForgeReadFailed
     */
    private function objectAt(string $path): array
    {
        $answer = $this->calls->readInPlace($path, [])->body;
        try {
            $decoded = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered a landing read with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `[]` decodes to the same empty array as `{}`, so only the first character tells an object from a list.
        return is_array($decoded) && str_starts_with(ltrim($answer), '{') ? $decoded : throw new ForgeReadFailed('GitHub answered a landing read with something other than an object.');
    }

    /**
     * @param array<mixed> $data
     */
    private function commitIn(array $data, string $key): CommitId
    {
        try {
            return new CommitId($this->textIn($data, $key, 'sha'));
        } catch (CommitIdMalformed $malformed) {
            throw new ForgeReadFailed(sprintf('GitHub answered a landing read with a malformed %s commit.', $key), $malformed->getCode(), previous: $malformed);
        }
    }

    /**
     * @param array<mixed> $data
     */
    private function textIn(array $data, string ...$keys): string
    {
        $value = $data;
        foreach ($keys as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return is_string($value) && '' !== $value ? $value : throw new ForgeReadFailed(sprintf('GitHub answered a landing read without "%s".', implode('.', $keys)));
    }

    /**
     * @param array<mixed> $item
     */
    private function updatedAtOf(array $item): DateTimeImmutable
    {
        return $this->moments->parse($this->textIn($item, 'updated_at'));
    }

    // Every label must have a name, because a label the read cannot name could be the one that stops the landing.
    /**
     * @param array<mixed> $item
     */
    private function labelsOf(array $item): Labels
    {
        $labels = $item['labels'] ?? null;
        if (!is_array($labels)) {
            throw new ForgeReadFailed('GitHub answered a landing read without its labels.');
        }

        return new Labels(...array_map(fn (mixed $label): string => is_array($label) ? $this->textIn($label, 'name') : throw new ForgeReadFailed('GitHub answered a landing read with a label that has no name.'), array_values($labels)));
    }
}
