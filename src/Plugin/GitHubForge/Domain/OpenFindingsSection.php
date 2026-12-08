<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Plugin\Forge\Contract\CommitId;

// Intakt's own part of a pull request's text, between hidden markers on lines of their own outside fenced code, so a later split approval or a retry replaces the last complete section and a person's edits around it stay; a plain approval leaves it, since it names its own head. A complete section a person copies below it becomes the one replaced, and the one above stays.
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
        [$start, $end, $open] = $this->ownSection($body);

        if (null === $start || null === $end) {
            return '' === trim($body) ? $marked : rtrim($body).(null === $open ? '' : "\n".$open)."\n\n".$marked;
        }

        return substr($body, 0, $start).$marked.substr($body, $end);
    }

    // Byte offsets of the last complete section: markers each on a line of their own and outside a fenced code block, the end after the last start before it, so a marker quoted inside a person's text or shown in a code example is never taken for the section, and a lone start a person wrote below it leaves the section where it is. The fence still open at the end is closed before an appended section, which would otherwise land inside it and never be found again.
    /**
     * @return array{?int, ?int, ?string}
     */
    private function ownSection(string $body): array
    {
        $section = [null, null];
        $start = null;
        $fence = null;
        $offset = 0;

        foreach (explode("\n", $body) as $line) {
            $bare = rtrim($line, "\r");
            $fence = $this->fenceAfter($bare, $fence);

            if (null !== $fence || $this->isFence($bare)) {
                $start = null;
            } elseif (self::START === $bare) {
                $start = $offset;
            } elseif (self::END === $bare && null !== $start) {
                $section = [$start, $offset + strlen($bare)];
                $start = null;
            }

            $offset += strlen($line) + 1;
        }

        return [...$section, $fence];
    }

    // By CommonMark's fence rules, because GitHub renders the text that way: a marker inside a fence is part of a person's example, never Intakt's section.
    private function fenceAfter(string $line, ?string $open): ?string
    {
        if (1 !== preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $match)) {
            return $open;
        }

        if (null === $open) {
            return '`' === $match[1][0] && str_contains($match[2], '`') ? null : $match[1];
        }

        return $match[1][0] === $open[0] && strlen($match[1]) >= strlen($open) && '' === trim($match[2]) ? null : $open;
    }

    private function isFence(string $line): bool
    {
        return 1 === preg_match('/^ {0,3}(`{3,}|~{3,})/', $line);
    }
}
