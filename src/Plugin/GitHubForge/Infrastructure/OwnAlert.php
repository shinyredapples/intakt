<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// One rule for the recorded alert and the search, because an alert only one of them recognizes would be filed a second time.
final readonly class OwnAlert
{
    public function __construct(
        public string $author,
        private string $marker,
    ) {
    }

    // Open, not a pull request, by this App and carrying the marker, because anyone can copy the marker into an issue of their own and a closed alert was dealt with. The marker at the end, where only this code writes it, because this App also files issues whose text a model wrote.
    /**
     * @param array<mixed> $issue
     */
    public function is(array $issue): bool
    {
        $body = $issue['body'] ?? null;

        return 'open' === ($issue['state'] ?? null) && !array_key_exists('pull_request', $issue) && OwnIssues::isBy($this->author, $issue) && is_string($body) && str_ends_with(rtrim($body), $this->marker);
    }
}
