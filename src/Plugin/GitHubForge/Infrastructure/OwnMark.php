<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// The marker together with this App's account, because anyone can copy the marker into an issue of their own.
final readonly class OwnMark
{
    public function __construct(
        public string $author,
        private string $marker,
    ) {
    }

    // Open and not a pull request, because a closed one was dealt with. Anywhere in the body, because a person may add a note below the marker.
    /**
     * @param array<mixed> $issue
     */
    public function isOn(array $issue): bool
    {
        return 'open' === ($issue['state'] ?? null) && !array_key_exists('pull_request', $issue) && OwnIssues::isBy($this->author, $issue) && str_contains($this->bodyOf($issue), $this->marker);
    }

    // For an issue no number names, only at the end, where this code writes it, because this App also files issues whose text a model wrote and which may quote the marker.
    /**
     * @param array<mixed> $issue
     */
    public function ends(array $issue): bool
    {
        return $this->isOn($issue) && str_ends_with(rtrim($this->bodyOf($issue)), $this->marker);
    }

    /**
     * @param array<mixed> $issue
     */
    private function bodyOf(array $issue): string
    {
        $body = $issue['body'] ?? null;

        return is_string($body) ? $body : '';
    }
}
