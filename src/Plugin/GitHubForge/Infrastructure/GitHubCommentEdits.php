<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// GraphQL, because the REST listing shows an edit only as a changed time in whole seconds, so an edit in the second of the posting looks like none; GraphQL records the edit itself.
final readonly class GitHubCommentEdits
{
    // The most ids one `nodes` query takes, because GitHub refuses a longer list whole.
    private const int IDS = 100;
    private const int UNAUTHORIZED = 401;
    private const string QUERY = <<<'GRAPHQL'
        query ($ids: [ID!]!) {
          nodes(ids: $ids) {
            ... on IssueComment { id lastEditedAt includesCreatedEdit }
          }
        }
        GRAPHQL;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
    ) {
    }

    // Asked after the comments were listed, because an edit made before the listing is then always seen; one made after it refuses the comment too, which only costs the owner a new one.
    /**
     * @param array<int, IssueComment> $comments
     *
     * @return array<int, IssueComment>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function neverEditedOf(array $comments): array
    {
        $ids = array_map($this->idOf(...), $comments);
        $unedited = [];
        foreach (array_chunk($ids, self::IDS) as $asked) {
            $unedited = [...$unedited, ...$this->uneditedAmong($asked)];
        }

        return array_intersect_key($comments, array_intersect($ids, $unedited));
    }

    private function idOf(IssueComment $comment): string
    {
        return $comment->nodeId ?? throw new ForgeReadFailed('GitHub listed a comment without the id its edits are read by.');
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function uneditedAmong(array $ids): array
    {
        $nodes = $this->nodesIn($this->answer($ids));
        // A comment left out fails instead of counting either way, because nothing then says whether its text is still its author's.
        if ([] !== array_diff($ids, array_map($this->idIn(...), $nodes))) {
            throw new ForgeReadFailed('GitHub did not answer the edits of every comment asked for.');
        }

        return array_values(array_diff($ids, array_map($this->idIn(...), array_filter($nodes, $this->showsAnEdit(...)))));
    }

    /**
     * @param list<string> $ids
     */
    private function answer(array $ids): string
    {
        $options = ['auth_bearer' => $this->bearer(), 'headers' => ['Accept' => 'application/vnd.github+json'], 'json' => ['query' => self::QUERY, 'variables' => ['ids' => $ids]]];

        try {
            $response = $this->calls->query($options);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        return $status >= 200 && $status < 300 ? $body : throw new ForgeReadFailed(sprintf('GitHub answered %d to a read of the comment edits.', $status), previous: self::UNAUTHORIZED === $status ? new ForgeCredentialsRefused() : null);
    }

    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted|InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeReadFailed('No GitHub read of the comment edits: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(string $failure): ForgeReadFailed
    {
        return new ForgeReadFailed(sprintf('GitHub could not be reached (%s).', $failure));
    }

    /**
     * @return list<array<mixed>>
     */
    private function nodesIn(string $body): array
    {
        try {
            $answer = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered the comment edits as something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        $data = is_array($answer) ? ($answer['data'] ?? null) : null;
        $nodes = is_array($data) ? ($data['nodes'] ?? null) : null;
        // Any error fails the read, also beside partial data, because the field that failed may be the edit.
        if (!is_array($answer) || array_key_exists('errors', $answer) || !is_array($nodes)) {
            throw new ForgeReadFailed('GitHub answered the comment edits with errors or without the comments.');
        }

        return array_map(static fn (mixed $node): array => is_array($node) ? $node : throw new ForgeReadFailed('GitHub did not answer the edits of every comment asked for.'), array_values($nodes));
    }

    /**
     * @param array<mixed> $node
     */
    private function idIn(array $node): string
    {
        $id = $node['id'] ?? null;

        return is_string($id) ? $id : throw new ForgeReadFailed('GitHub answered the edits of a comment without its id.');
    }

    /**
     * @param array<mixed> $node
     */
    private function showsAnEdit(array $node): bool
    {
        // False for a missing time, because null is GitHub's answer for a comment nobody edited and must not stand in for no answer.
        $lastEdit = array_key_exists('lastEditedAt', $node) ? $node['lastEditedAt'] : false;
        $edited = $node['includesCreatedEdit'] ?? null;
        if ((null !== $lastEdit && !is_string($lastEdit)) || !is_bool($edited)) {
            throw new ForgeReadFailed('GitHub answered a comment without its edits.');
        }

        return null !== $lastEdit || $edited;
    }
}
