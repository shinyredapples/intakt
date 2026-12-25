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
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;
use JsonException;
use Override;
use stdClass;

// Each answer is checked against what was asked, because an answer for another pull request, issue, repository or branch must fail the landing, never pass it.
final readonly class GitHubLandingReads implements LandingReads
{
    // What people change on a pull request and a push leaves alone. The comment counts stand for the comments, because the answer holds no comment text.
    private const array CONTENT = ['title', 'body', 'draft', 'locked', 'assignees', 'comments', 'review_comments'];

    public function __construct(
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
        private SteeringIdentities $identities,
    ) {
    }

    #[Override]
    public function pullRequestOf(string $project, ChangeId $change): LandingPullRequest
    {
        $address = PullRequestAddress::of($change);
        $repository = $this->repositories->addressOf($project);
        if (!$address->isIn($repository)) {
            throw ChangeNotFound::named($change);
        }

        $pull = $this->objectAt($address->pullRequestPath());

        return new LandingPullRequest($address->stateIn(get_object_vars($pull)), $this->commitIn($pull, 'head'), $this->textIn($pull, 'base', 'ref'), $this->updatedAtOf($pull), $this->labelsOf($pull), $this->branchIn($pull, $repository), $this->contentOf($pull), $this->isOpenedByIntakt($pull), $this->isDraft($pull));
    }

    // GitHub answers a pull request on the issues path too, so an answer that is one is not the task asked for.
    #[Override]
    public function taskOf(string $project, int $number): LandingTask
    {
        $issue = $this->objectAt($this->repositories->addressOf($project)->path().'/issues/'.$number);
        if ($number !== ($issue->number ?? null) || property_exists($issue, 'pull_request')) {
            throw new ForgeReadFailed(sprintf('GitHub answered the read of issue #%d with something else.', $number));
        }

        $open = match ($issue->state ?? null) {
            'open' => true,
            'closed' => false,
            default => throw new ForgeReadFailed(sprintf('GitHub answered the read of issue #%d without a known state.', $number)),
        };

        return new LandingTask($open, $this->updatedAtOf($issue), $this->labelsOf($issue));
    }

    // GitHub compares owner and repository names without case, so the configured spelling may differ from the answer's.
    #[Override]
    public function mainOf(string $project): BranchTip
    {
        $address = $this->repositories->addressOf($project);
        $repository = $this->objectAt($address->path());
        if (0 !== strcasecmp($address->owner().'/'.$address->name(), $this->textIn($repository, 'full_name'))) {
            throw new ForgeReadFailed(sprintf('GitHub answered the read of repository %s/%s with another repository.', $address->owner(), $address->name()));
        }

        $name = $this->textIn($repository, 'default_branch');
        $branch = $this->objectAt($address->path().'/branches/'.implode('/', array_map(rawurlencode(...), explode('/', $name))));
        if ($name !== ($branch->name ?? null)) {
            throw new ForgeReadFailed(sprintf('GitHub answered the read of branch %s with another branch.', $name));
        }

        return new BranchTip($name, $this->commitIn($branch, 'commit'));
    }

    // Read in place, because what answers after a redirect is not the item asked for. Decoded as objects, because only then does `{}` stay apart from `[]`.
    /**
     * @throws ForgeReadFailed
     */
    private function objectAt(string $path): stdClass
    {
        try {
            $decoded = json_decode($this->calls->readInPlace($path, [])->body, false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered a landing read with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        return $decoded instanceof stdClass ? $decoded : throw new ForgeReadFailed('GitHub answered a landing read with something other than an object.');
    }

    private function commitIn(stdClass $data, string $key): CommitId
    {
        try {
            return new CommitId($this->textIn($data, $key, 'sha'));
        } catch (CommitIdMalformed $malformed) {
            throw new ForgeReadFailed(sprintf('GitHub answered a landing read with a malformed %s commit.', $key), $malformed->getCode(), previous: $malformed);
        }
    }

    private function textIn(stdClass $data, string ...$keys): string
    {
        $value = $data;
        foreach ($keys as $key) {
            $value = $value instanceof stdClass ? (get_object_vars($value)[$key] ?? null) : null;
        }

        return is_string($value) && '' !== $value ? $value : throw new ForgeReadFailed(sprintf('GitHub answered a landing read without "%s".', implode('.', $keys)));
    }

    private function updatedAtOf(stdClass $item): DateTimeImmutable
    {
        return $this->moments->parse($this->textIn($item, 'updated_at'));
    }

    // A list of named labels only, because a label the read cannot name, or labels that are no list, could hide the one that stops the landing.
    private function labelsOf(stdClass $item): Labels
    {
        $labels = $item->labels ?? null;
        if (!is_array($labels)) {
            throw new ForgeReadFailed('GitHub answered a landing read without a list of labels.');
        }

        return new Labels(...array_map(fn (mixed $label): string => $label instanceof stdClass ? $this->textIn($label, 'name') : throw new ForgeReadFailed('GitHub answered a landing read with a label that has no name.'), $labels));
    }

    // Null for a head in a fork or in a deleted repository, because GitHub answers `head.repo` as that repository or null, and only a branch of the project itself is Intakt's to push to.
    private function branchIn(stdClass $pull, RepositoryAddress $repository): ?string
    {
        $branch = $this->textIn($pull, 'head', 'ref');
        $head = $pull->head ?? null;
        $source = $head instanceof stdClass ? ($head->repo ?? null) : null;
        if (!$source instanceof stdClass) {
            return null;
        }

        return 0 === strcasecmp($repository->owner().'/'.$repository->name(), $this->textIn($source, 'full_name')) ? $branch : null;
    }

    // Values as answered, because they are only ever compared with another answer; a missing one fails the read, because an edit of it would go unseen. The labels by name and the milestone by title, because the rest of either changes without anyone touching this pull request.
    private function contentOf(stdClass $pull): string
    {
        $answered = get_object_vars($pull);
        foreach ([...self::CONTENT, 'milestone'] as $field) {
            if (!array_key_exists($field, $answered)) {
                throw new ForgeReadFailed(sprintf('GitHub answered a landing read without "%s".', $field));
            }
        }

        $content = [
            ...array_intersect_key($answered, array_flip(self::CONTENT)),
            'labels' => iterator_to_array($this->labelsOf($pull), false),
            'milestone' => null === $answered['milestone'] ? null : $this->textIn($pull, 'milestone', 'title'),
        ];
        ksort($content);

        return hash('sha256', json_encode($content, JSON_THROW_ON_ERROR));
    }

    // This App's own name is asked for last, because only that needs a read.
    private function isOpenedByIntakt(stdClass $pull): bool
    {
        $author = $this->textIn($pull, 'user', 'login');

        try {
            return $this->identities->isBot($author) && $this->identities->isOwn($author);
        } catch (TrustNotChecked $unanswered) {
            throw new ForgeReadFailed(sprintf('The author of a landing pull request could not be checked against this App: %s', $unanswered->getMessage()), 0, $unanswered);
        }
    }

    // Refused unless it is a boolean, because a draft read as ready would land a pull request its owner parked.
    private function isDraft(stdClass $pull): bool
    {
        $draft = $pull->draft ?? null;

        return is_bool($draft) ? $draft : throw new ForgeReadFailed('GitHub answered a landing read without a boolean "draft".');
    }
}
