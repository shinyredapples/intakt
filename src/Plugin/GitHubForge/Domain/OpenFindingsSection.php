<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Plugin\Forge\Contract\CommitId;

// Intakt's own part of a pull request's text, between hidden markers on lines of their own, so a later split approval or a retry replaces it and a person's edits around it stay; a plain approval leaves it, since it names its own head.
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
        [$start, $end] = $this->ownSection($body);

        if (null === $start || null === $end) {
            return '' === trim($body) ? $marked : rtrim($body)."\n\n".$marked;
        }

        return substr($body, 0, $start).$marked.substr($body, $end);
    }

    // Byte offsets of the section's own markers, each a line of its own, the end after the last start, so a marker quoted inside a person's text is never taken for the section and the text between it and the real section stays.
    /**
     * @return array{?int, ?int}
     */
    private function ownSection(string $body): array
    {
        $start = null;
        $end = null;
        $offset = 0;

        foreach (explode("\n", $body) as $line) {
            $bare = rtrim($line, "\r");

            if (self::START === $bare) {
                $start = $offset;
                $end = null;
            } elseif (self::END === $bare && null !== $start && null === $end) {
                $end = $offset + strlen($bare);
            }

            $offset += strlen($line) + 1;
        }

        return [$start, $end];
    }
}
