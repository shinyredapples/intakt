<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Plugin\Forge\Contract\CommitId;

// Intakt's own part of a pull request's text, between hidden markers, so a later approval or a retry replaces it and a person's edits around it stay.
final readonly class OpenFindingsSection
{
    private const string START = '<!-- intakt-open-findings -->';
    private const string END = '<!-- /intakt-open-findings -->';

    public function __construct(
        private string $section,
    ) {
    }

    // Null when nothing is to be written: the pull request moved past the judged head (the section would name findings of a head it no longer shows), or its text already holds the section.
    /**
     * @param array<mixed> $pull
     */
    public function bodyFor(array $pull, CommitId $head): ?string
    {
        $current = is_array($pull['head'] ?? null) ? $pull['head']['sha'] ?? null : null;
        if ($current !== $head->hash) {
            return null;
        }

        $body = is_string($pull['body'] ?? null) ? $pull['body'] : '';
        $written = $this->withSection($body);

        return $written === $body ? null : $written;
    }

    private function withSection(string $body): string
    {
        $marked = self::START."\n".$this->section."\n".self::END;
        $start = strpos($body, self::START);
        $end = false === $start ? false : strpos($body, self::END, $start);

        if (false === $start || false === $end) {
            return '' === trim($body) ? $marked : rtrim($body)."\n\n".$marked;
        }

        return substr($body, 0, $start).$marked.substr($body, $end + strlen(self::END));
    }
}
