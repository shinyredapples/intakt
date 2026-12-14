<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Contract\TrustNotChecked;
use NoDiscard;
use Psr\Log\LoggerInterface;
use Throwable;

// A person is trusted exactly when their label or comment would steer, and an App when it pushed its own head into the base repository, because only an account that can write the contents can push there; asked on each call, because write access can be taken away between two heads.
final readonly class GitHubAuthorTrust implements AuthorTrust
{
    // Only the App's own push counts, because a merge into the branch may carry another account's commits.
    private const array PUSHES = ['push', 'force_push', 'branch_creation'];

    public function __construct(
        private TrustAnswers $github,
        private CheckedInstallationTokens $tokens,
        private SteeringTrustCheck $trust,
        private LoggerInterface $logger,
    ) {
    }

    #[NoDiscard('an author nobody looks at may run code on the host')]
    public function isAuthorTrusted(ChangeId $change, CommitId $head): bool
    {
        try {
            return $this->trustOfAuthor(PullRequestAddress::of($change), $head);
            // Boundary: logs any failure and counts the author as untrusted, because a check that cannot answer must never let a head run.
        } catch (Throwable $unanswered) {
            $this->logger->warning('The pull request author counts as untrusted, because the trust check could not answer.', ['change' => $change->value, 'exception' => $unanswered]);

            return false;
        }
    }

    private function trustOfAuthor(PullRequestAddress $pull, CommitId $admitted): bool
    {
        $answer = $this->github->ofInstallation($pull->pullRequestPath(), $this->tokens->current()->value);
        [$login, $type, $account] = $this->authorOf($answer);

        if (!$this->isFromTheBaseRepository($answer, $pull)) {
            return false;
        }

        // Any other account type (an organization, a mannequin) never opens a pull request it could stand behind, so it counts as untrusted.
        return match ($type) {
            'User' => $this->trust->check($pull->owner.'/'.$pull->repository, $login)->steers(),
            'Bot' => $this->pushedItsOwnHead($pull, $this->admittedHeadOf($answer, $admitted), $account ?? throw TrustNotChecked::becauseTheAnswerIsInvalid()),
            default => false,
        };
    }

    /**
     * @param array<mixed> $answer
     *
     * @return array{string, string, ?int}
     */
    private function authorOf(array $answer): array
    {
        $user = $answer['user'] ?? null;
        $login = is_array($user) ? ($user['login'] ?? null) : null;
        $type = is_array($user) ? ($user['type'] ?? null) : null;
        $account = is_array($user) ? ($user['id'] ?? null) : null;

        return is_string($login) && is_string($type) ? [$login, $type, is_int($account) ? $account : null] : throw TrustNotChecked::becauseTheAnswerIsInvalid();
    }

    /**
     * @param array<mixed> $answer
     */
    private function isFromTheBaseRepository(array $answer, PullRequestAddress $pull): bool
    {
        // A fork's owner can push new heads under the author's name, so only a head in the base repository counts; a deleted fork has no repository and counts as foreign.
        $head = $answer['head'] ?? null;

        if (!is_array($head) || !array_key_exists('repo', $head)) {
            throw TrustNotChecked::becauseTheAnswerIsInvalid();
        }

        if (null === $head['repo']) {
            return false;
        }

        $name = is_array($head['repo']) ? ($head['repo']['full_name'] ?? null) : null;

        return is_string($name) ? 0 === strcasecmp($name, $pull->owner.'/'.$pull->repository) : throw TrustNotChecked::becauseTheAnswerIsInvalid();
    }

    // Null when the branch moved since the caller admitted its head, because the App's push of the newer head would vouch for a head another account pushed; the next head is asked about on its own (#5102).
    /**
     * @param array<mixed> $answer
     *
     * @return array{ref: string, sha: string}|null
     */
    private function admittedHeadOf(array $answer, CommitId $admitted): ?array
    {
        $head = is_array($answer['head'] ?? null) ? $answer['head'] : [];
        $ref = $head['ref'] ?? null;
        $sha = $head['sha'] ?? null;

        if (!is_string($ref) || '' === $ref || !is_string($sha) || '' === $sha) {
            throw TrustNotChecked::becauseTheAnswerIsInvalid();
        }

        return $sha === $admitted->hash ? ['ref' => $ref, 'sha' => $sha] : null;
    }

    // GitHub answers the collaborator permission of an App's bot account with `none` whatever its installation may write, so the App's write access is read from the branch's activity: the newest entry that set the branch to this head names who put it there, and the author's own account id must be that actor (#5102).
    /**
     * @param array{ref: string, sha: string}|null $head
     */
    private function pushedItsOwnHead(PullRequestAddress $pull, ?array $head, int $account): bool
    {
        if (null === $head) {
            return false;
        }

        $query = http_build_query(['ref' => 'refs/heads/'.$head['ref'], 'direction' => 'desc', 'per_page' => 100]);
        $answer = $this->github->ofInstallation($pull->repositoryPath().'/activity?'.$query, $this->tokens->current()->value);
        $arrival = array_find($this->activitiesIn($answer), static fn (array $activity): bool => $head['sha'] === $activity['after']);

        return null !== $arrival && in_array($arrival['type'], self::PUSHES, true) && $account === $arrival['actor'];
    }

    /**
     * @param array<mixed> $answer
     *
     * @return list<array{after: string, type: string, actor: ?int}>
     */
    private function activitiesIn(array $answer): array
    {
        if (!array_is_list($answer)) {
            throw TrustNotChecked::becauseTheAnswerIsInvalid();
        }

        return array_map($this->activityOf(...), $answer);
    }

    /**
     * @return array{after: string, type: string, actor: ?int}
     */
    private function activityOf(mixed $activity): array
    {
        $after = is_array($activity) ? ($activity['after'] ?? null) : null;
        $type = is_array($activity) ? ($activity['activity_type'] ?? null) : null;
        $account = is_array($activity) && array_key_exists('actor', $activity) ? $this->accountOf($activity['actor']) : false;

        return is_string($after) && is_string($type) && false !== $account ? ['after' => $after, 'type' => $type, 'actor' => $account] : throw TrustNotChecked::becauseTheAnswerIsInvalid();
    }

    // A null actor is kept and never matches, because GitHub leaves the actor of a deleted account null; any other actor must be an object with an integer id, because a bare number names no account GitHub vouches for.
    private function accountOf(mixed $actor): int|false|null
    {
        if (null === $actor) {
            return null;
        }

        $account = is_array($actor) ? ($actor['id'] ?? null) : null;

        return is_int($account) ? $account : false;
    }
}
