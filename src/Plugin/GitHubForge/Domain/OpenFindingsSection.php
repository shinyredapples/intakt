<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Plugin\Forge\Contract\CommitId;

// Intakt's own part of a pull request's text, between hidden markers on lines of their own outside fenced code, so a later split approval with open P2s or a retry replaces the last complete section and a person's edits around it stay; a plain approval, or a split approval on P3s alone, leaves it, since it names its own head. Closing keywords in the section are broken, so a quoted `Fixes #n` closes nothing. A complete section a person copies below it becomes the one replaced, and the one above stays.
final readonly class OpenFindingsSection
{
    private const string START = '<!-- intakt-open-findings -->';
    private const string END = '<!-- /intakt-open-findings -->';
    // GitHub's closing keywords, broken with a word joiner after the word, because a reviewer's text that quotes `Fixes #12` would otherwise close #12 on merge and make the pull request a rework of it for work intake (IssueReferences::closedBy()).
    private const string CLOSING_KEYWORD = '/\b(close[sd]?|fix(?:e[sd])?|resolve[sd]?)\b/i';
    private const string WORD_JOINER = "\u{2060}";
    // CommonMark HTML blocks of kinds 1 and 2 (https://spec.commonmark.org/0.31.2/#html-blocks), by opener and the closer that ends them, because a fence line inside one is no fence and a marker inside one is hidden text, never the section.
    private const array HTML_BLOCKS = [
        '/^ {0,3}<(pre|script|style|textarea)(?:[ \t>]|$)/i' => '</{tag}>',
        '/^ {0,3}<!--/' => '-->',
    ];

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
        if (self::headOf($pull) !== $head->hash) {
            return null;
        }

        $body = self::bodyOf($pull);
        $written = $this->withSection($body);

        return $written === $body ? null : $written;
    }

    // Empty for a null body, because GitHub sends null for a description that was never written.
    /**
     * @param array<mixed> $pull
     */
    public static function bodyOf(array $pull): string
    {
        return is_string($pull['body'] ?? null) ? $pull['body'] : '';
    }

    /**
     * @param array<mixed> $pull
     */
    public static function headOf(array $pull): ?string
    {
        $head = is_array($pull['head'] ?? null) ? $pull['head']['sha'] ?? null : null;

        return is_string($head) ? $head : null;
    }

    private function withSection(string $body): string
    {
        $marked = self::START."\n".$this->withoutClosingKeywords($this->section)."\n".self::END;
        [$start, $end, $open] = $this->ownSection($body);

        if (null === $start || null === $end) {
            return '' === trim($body) ? $marked : rtrim($body).(null === $open ? '' : "\n".$open)."\n\n".$marked;
        }

        return substr($body, 0, $start).$marked.substr($body, $end);
    }

    private function withoutClosingKeywords(string $text): string
    {
        return preg_replace(self::CLOSING_KEYWORD, '$1'.self::WORD_JOINER, $text) ?? $text;
    }

    // Byte offsets of the last complete section: markers each on a line of their own and outside a fenced code block or an HTML block, the end after the last start before it, so a marker quoted inside a person's text or shown in a code example is never taken for the section, and a lone start a person wrote below it leaves the section where it is. The fence or HTML block still open at the end is closed before an appended section, which would otherwise land inside it and never be found again.
    /**
     * @return array{?int, ?int, ?string}
     */
    private function ownSection(string $body): array
    {
        $section = [null, null];
        $start = null;
        $blocks = [null, null];
        $offset = 0;

        foreach (explode("\n", $body) as $line) {
            $bare = rtrim($line, "\r");
            [$blocks, $hidden] = $this->blocksAfter($bare, $blocks);

            if ($hidden) {
                $start = null;
            } elseif (self::START === $bare) {
                $start = $offset;
            } elseif (self::END === $bare && null !== $start) {
                $section = [$start, $offset + strlen($bare)];
                $start = null;
            }

            $offset += strlen($line) + 1;
        }

        return [...$section, $blocks[0] ?? $blocks[1]];
    }

    // The fence and the HTML block open after the line, and whether the line is code or HTML, because GitHub reads a fence line inside an HTML block as HTML and an HTML opener inside a fence as code.
    /**
     * @param array{?string, ?string} $open
     *
     * @return array{array{?string, ?string}, bool}
     */
    private function blocksAfter(string $line, array $open): array
    {
        [$fence, $html] = $open;
        if (null === $fence) {
            [$html, $inHtml] = $this->htmlAfter($line, $html);
            if ($inHtml) {
                return [[null, $html], true];
            }
        }

        $fence = $this->fenceAfter($line, $fence);

        return [[$fence, null], null !== $fence || $this->isFence($line)];
    }

    // A line that opens and closes a block on its own is outside it, because each marker is such an HTML comment.
    /**
     * @return array{?string, bool}
     */
    private function htmlAfter(string $line, ?string $open): array
    {
        if (null !== $open) {
            return [false !== stripos($line, $open) ? null : $open, true];
        }

        [$closer, $rest] = $this->htmlOpenedBy($line) ?? [null, ''];
        if (null === $closer) {
            return [null, false];
        }

        return false !== stripos($rest, $closer) ? [null, false] : [$closer, true];
    }

    // The closer and the rest of the line, because CommonMark ends an HTML block on the line that holds its closer, the opening line included.
    /**
     * @return array{string, string}|null
     */
    private function htmlOpenedBy(string $line): ?array
    {
        foreach (self::HTML_BLOCKS as $opener => $closer) {
            if (1 === preg_match($opener, $line, $match)) {
                return [str_replace('{tag}', strtolower($match[1] ?? ''), $closer), substr($line, strlen($match[0]))];
            }
        }

        return null;
    }

    // By CommonMark's fence rules, because GitHub renders the text that way: a marker inside a fence is part of a person's example, never Intakt's section. The open fence keeps its opener's leading spaces, because a closer at column 0 would end the list item an indented fence sits in and open a new fence around the appended section.
    private function fenceAfter(string $line, ?string $open): ?string
    {
        if (1 !== preg_match('/^( {0,3})(`{3,}|~{3,})(.*)$/', $line, $match)) {
            return $open;
        }

        if (null === $open) {
            return '`' === $match[2][0] && str_contains($match[3], '`') ? null : $match[1].$match[2];
        }

        $delimiter = ltrim($open, ' ');

        return $match[2][0] === $delimiter[0] && strlen($match[2]) >= strlen($delimiter) && '' === trim($match[3]) ? null : $open;
    }

    private function isFence(string $line): bool
    {
        return 1 === preg_match('/^ {0,3}(`{3,}|~{3,})/', $line);
    }
}
