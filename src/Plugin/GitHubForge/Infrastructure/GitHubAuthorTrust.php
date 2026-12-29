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

// A person is trusted exactly when their label or comment would steer, and an App when it pushed to its branch in the base repository, because only an account that can write the contents can push there, and a trusted account pushed the head; asked on each call, because write access can be taken away between two heads.
final readonly class GitHubAuthorTrust implements AuthorTrust
{
    // A merge is no push here, because it may carry another account's commits.
    private const array PUSHES = ['push', 'force_push', 'branch_creation'];
    private const string DELETION = 'branch_deletion';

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
            'User' => $this->mayPersonSteer($pull, $login),
            'Bot' => $this->isBranchPushedByTrustedAccounts($pull, $this->admittedHeadOf($answer, $admitted), $account ?? throw TrustNotChecked::becauseTheAnswerIsInvalid()),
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

    private function mayPersonSteer(PullRequestAddress $pull, string $login): bool
    {
        return $this->trust->check($pull->owner.'/'.$pull->repository, $login)->steers();
    }

    // Null when the branch moved since the caller admitted its head, because the push of the newer head would vouch for a head another account pushed; the next head is asked about on its own (#5102).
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

    // GitHub answers the collaborator permission of an App's bot account with `none` whatever its installation may write, so the App's write access is read from the branch's activity (#5102): a push by the author's own account id, of this head or before it, shows that the author can write, because an App that cannot may still open a pull request of a branch somebody else pushed, and the newest entry that set the branch to this head names the account that must be trusted for it (#6210).
    /**
     * @param array{ref: string, sha: string}|null $head
     */
    private function isBranchPushedByTrustedAccounts(PullRequestAddress $pull, ?array $head, int $author): bool
    {
        if (null === $head) {
            return false;
        }

        $query = http_build_query(['ref' => 'refs/heads/'.$head['ref'], 'direction' => 'desc', 'per_page' => 100]);
        $activities = $this->activitiesIn($this->github->ofInstallation($pull->repositoryPath().'/activity?'.$query, $this->tokens->current()->value));

        $newest = array_find_key($activities, static fn (array $activity): bool => $head['sha'] === $activity['after']);

        if (null === $newest) {
            return false;
        }

        // Newer entries are left out, because the branch can move after the pull request was read, and the author's first push after this head does not show that it could write when the head arrived.
        $untilHead = array_slice($activities, $newest);
        // Entries before the last deletion are left out, because they belong to an earlier branch of the same name, whose pushes say nothing about this one.
        $ofThisBranch = array_slice($untilHead, 0, array_find_key($untilHead, static fn (array $activity): bool => self::DELETION === $activity['type']));

        if (!array_any($ofThisBranch, static fn (array $activity): bool => in_array($activity['type'], self::PUSHES, true) && $author === ($activity['actor']['id'] ?? null))) {
            return false;
        }

        $arrival = $activities[$newest];

        if (null === $arrival['actor'] || !in_array($arrival['type'], self::PUSHES, true)) {
            return false;
        }

        return $author === $arrival['actor']['id'] || $this->isTrustedPusher($pull, $arrival['actor']);
    }

    /**
     * @param array<mixed> $answer
     *
     * @return list<array{after: string, type: string, actor: array{id: int, login: mixed, type: mixed}|null}>
     */
    private function activitiesIn(array $answer): array
    {
        if (!array_is_list($answer)) {
            throw TrustNotChecked::becauseTheAnswerIsInvalid();
        }

        return array_map($this->activityOf(...), $answer);
    }

    /**
     * @return array{after: string, type: string, actor: array{id: int, login: mixed, type: mixed}|null}
     */
    private function activityOf(mixed $activity): array
    {
        $after = is_array($activity) ? ($activity['after'] ?? null) : null;
        $type = is_array($activity) ? ($activity['activity_type'] ?? null) : null;

        if (!is_array($activity) || !is_string($after) || !is_string($type) || !array_key_exists('actor', $activity)) {
            throw TrustNotChecked::becauseTheAnswerIsInvalid();
        }

        return ['after' => $after, 'type' => $type, 'actor' => $this->actorOf($activity['actor'])];
    }

    // A null actor is kept and never counts, because GitHub leaves the actor of a deleted account null; any other actor must be an object with an integer id, because a bare number names no account GitHub vouches for. The login and type are judged only for the pusher of the head, because no other entry needs them.
    /**
     * @return array{id: int, login: mixed, type: mixed}|null
     */
    private function actorOf(mixed $actor): ?array
    {
        if (null === $actor) {
            return null;
        }

        $account = is_array($actor) ? ($actor['id'] ?? null) : null;

        return is_array($actor) && is_int($account) ? ['id' => $account, 'login' => $actor['login'] ?? null, 'type' => $actor['type'] ?? null] : throw TrustNotChecked::becauseTheAnswerIsInvalid();
    }

    // Another App counts by its push alone, because only an App with write access to the contents can push into the base repository and GitHub reports no permission for it; the account type tells it from a person, because a login proves nothing.
    /**
     * @param array{id: int, login: mixed, type: mixed} $pusher
     */
    private function isTrustedPusher(PullRequestAddress $pull, array $pusher): bool
    {
        if (!is_string($pusher['login']) || '' === $pusher['login'] || !is_string($pusher['type'])) {
            throw TrustNotChecked::becauseTheAnswerIsInvalid();
        }

        return match ($pusher['type']) {
            'User' => $this->mayPersonSteer($pull, $pusher['login']),
            'Bot' => true,
            default => false,
        };
    }
}
