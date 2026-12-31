<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Closure;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\StatusPublication;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// Read back before a verdict comment is posted, because Messenger retries a publication whose comment GitHub already stored, and the loop expects one comment per verdict.
final readonly class PostedComments
{
    private const int PAGE_SIZE = 100;
    private const int MAX_PAGES = 30;
    private const int UNAUTHORIZED = 401;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
        private string $appId,
    ) {
    }

    /**
     * @param list<string> $comments
     *
     * @return list<string>
     */
    public function notYetPosted(PullRequestAddress $address, string $marker, array $comments): array
    {
        return [] === $comments || $this->holdsOwn($address, static fn (string $body): bool => VerdictComments::endsWithMarker($body, $marker)) ? [] : $comments;
    }

    // The text compared too, because a publication that keeps its marker while its text changes (the review cycle hand-over at a new limit, issue #5293) must show its new text once, while a comment of the same text under the marker still counts: with other projects' references in code, as it is posted, or plain, as an earlier release posted it.
    /**
     * @param list<string> $comments
     *
     * @return list<string>
     */
    public function notYetShown(PullRequestAddress $address, string $marker, array $comments): array
    {
        return array_values(array_filter($comments, function (string $comment) use ($address, $marker): bool {
            $counted = [$comment, ...$this->repairedOrNone($address, $comment)];

            return !$this->holdsOwn($address, static fn (string $body): bool => array_any($counted, static fn (string $text): bool => VerdictComments::states($body, $text, $marker)));
        }));
    }

    // Each marker read before the first post, which the caller's verdict lock allows, because no other delivery of the round posts meanwhile.
    /**
     * @param array<string, list<string>> $byMarker
     *
     * @return list<string>
     */
    public function bodiesNotYetPosted(PullRequestAddress $address, array $byMarker, StatusPublication $publication = StatusPublication::Always): array
    {
        $bodies = [];
        foreach ($byMarker as $marker => $comments) {
            foreach (StatusPublication::UnlessPublished === $publication ? $this->notYetShown($address, $marker, $comments) : $this->notYetPosted($address, $marker, $comments) as $comment) {
                $bodies[] = VerdictComments::markedBody($address->otherProjectLinks()->unlinked($comment), $marker);
            }
        }

        return $bodies;
    }

    /**
     * @return list<string>
     */
    public function asksNotYetPosted(PullRequestAddress $address, PublishedVerdict $verdict): array
    {
        $bodies = [];
        foreach ([...$verdict->ownerAsks] as $index => $ask) {
            $marker = null === $verdict->askedDecision ? new OwnerAskMarker($verdict->head, $index + 1, $verdict->raisedBy) : new OwnerDecisionMarker($verdict->askedDecision, $index + 1);
            if (!$this->holdsOwn($address, $marker->marks(...))) {
                $bodies[] = VerdictComments::markedBody($address->otherProjectLinks()->unlinked($ask), $marker->text);
            }
        }

        return $bodies;
    }

    // The text and not only whether there is one, because a posted question is the only place that names its head once its record failed.
    /**
     * @param Closure(string): bool $matches
     */
    public function ownCommentWith(PullRequestAddress $address, Closure $matches): ?string
    {
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $comments = $this->page($address, $page);
            $own = array_find($comments, fn (mixed $comment): bool => $this->isOwnCommentWith($comment, $matches));
            if (is_array($own) && is_string($own['body'] ?? null)) {
                return $own['body'];
            }

            if (count($comments) < self::PAGE_SIZE) {
                return null;
            }
        }

        throw new ForgeWriteFailed('The pull request holds more comments than this forge reads before a post.');
    }

    /**
     * @param Closure(string): bool $matches
     */
    private function holdsOwn(PullRequestAddress $address, Closure $matches): bool
    {
        return null !== $this->ownCommentWith($address, $matches);
    }

    /**
     * @return list<mixed>
     */
    private function page(PullRequestAddress $address, int $page): array
    {
        $options = ['auth_bearer' => $this->bearer(), 'query' => ['per_page' => self::PAGE_SIZE, 'page' => $page], 'headers' => ['Accept' => 'application/vnd.github+json']];

        try {
            $response = $this->calls->asInstallation('GET', $address->issuePath().'/comments', $options);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        if ($status < 200 || $status >= 300) {
            throw new ForgeWriteFailed(sprintf('GitHub answered %d to a read of the comments before a post.', $status), previous: self::UNAUTHORIZED === $status ? new ForgeCredentialsRefused() : null);
        }

        return $this->listIn($body);
    }

    // None for a text that cannot be repaired, because an earlier release may have posted it plain and then it still counts; one not posted yet is refused when its body is built.
    /**
     * @return list<string>
     */
    private function repairedOrNone(PullRequestAddress $address, string $comment): array
    {
        try {
            return [$address->otherProjectLinks()->unlinked($comment)];
        } catch (ForgeWriteFailed) {
            return [];
        }
    }

    // Posted through this App, which GitHub alone sets, because anyone who learns the round's id can write its marker into a comment of their own; the marker only at the end, where the post puts it, so a finding that quotes another round's marker never counts.
    /**
     * @param Closure(string): bool $matches
     */
    private function isOwnCommentWith(mixed $comment, Closure $matches): bool
    {
        if (!is_array($comment) || !is_string($comment['body'] ?? null) || !$matches($comment['body'])) {
            return false;
        }

        return ThisApp::made($comment, $this->appId);
    }

    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted|InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeWriteFailed('No GitHub read of the comments before a post: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(string $failure): ForgeWriteFailed
    {
        return new ForgeWriteFailed(sprintf('GitHub could not be reached to read the comments before a post (%s).', $failure));
    }

    /**
     * @return list<mixed>
     */
    private function listIn(string $body): array
    {
        try {
            $comments = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeWriteFailed('GitHub listed the comments as something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `{}` decodes to the same empty array as `[]`, so only the answer's first character tells an empty object from an empty list.
        return is_array($comments) && array_is_list($comments) && str_starts_with(ltrim($body), '[') ? $comments : throw new ForgeWriteFailed('GitHub answered a comment listing that is not a list.');
    }
}
