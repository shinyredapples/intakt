<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use NoDiscard;

// A plain reference to another project's issue, pull request or commit puts an entry on that project's timeline that no later edit removes, so it is put in code before the text is posted. The rules are those of the `commits` gate (`Intakt\Gates\OtherProjectReferences`), which the application cannot call because the image holds no gates; OtherProjectLinksTest holds the two together.
final readonly class OtherProjectLinks
{
    private const string OPT_IN = '/\A<!--[ \t]*upstream-link:[ \t]*(?!-->)\S[^\r\n]*-->\z/';
    private const string ADDRESS = '(?:https?://)?(?:www\.)?github\.com/(?<repository>'.InlineMarkdown::REPOSITORY.')/(?:(?:issues|pull)/\d+|commit/[0-9a-f]{7,40})';
    // The end GitHub leaves out of a link it makes from a plain address (https://github.github.com/gfm/#extended-autolink-path-validation), and a "|", because one in code at the end of a line would add a cell to a row.
    private const string AFTER_THE_ADDRESS = '?!.,:*_~\'"|';

    // The repository the text is written to, as `owner/name`, because a reference to that one links no other project.
    public function __construct(
        private string $repository,
    ) {
    }

    #[NoDiscard]
    public function unlinked(string $text): string
    {
        return implode('', array_map($this->repaired(...), MarkdownBlock::allOf($text)));
    }

    private function repaired(MarkdownBlock $block): string
    {
        return match ($block->kind) {
            MarkdownLine::Code => $block->text,
            MarkdownLine::Html => $this->repairedHtml($block->text),
            MarkdownLine::Row => $this->repairedRow($block->text),
            default => $this->repairedProse($block->text),
        };
    }

    private function repairedHtml(string $html): string
    {
        $repaired = '';
        $offset = 0;

        foreach ($this->plainReferences($html, InlineMarkdown::partsOfHtml($html)) as $reference) {
            $repaired .= substr($html, $offset, $reference->start - $offset).$this->htmlCode($reference->text);
            $offset = $reference->end();
        }

        return $repaired.substr($html, $offset);
    }

    // Without those on a line that opts in, because the author gave a reason for a real link there.
    /**
     * @param list<InlinePart> $parts
     *
     * @return list<InlinePart>
     */
    private function plainReferences(string $text, array $parts): array
    {
        $optIns = $this->optInsAmong($parts);
        $linesOptedIn = array_map(fn (InlinePart $optIn): int => $this->lineOf($optIn, $text), $optIns);
        $references = array_filter(array_map($this->referenceIn(...), $parts));

        return array_values(array_filter($references, fn (InlinePart $reference): bool => !in_array($this->lineOf($reference, $text), $linesOptedIn, true)));
    }

    /**
     * @param list<InlinePart> $parts
     *
     * @return list<InlinePart>
     */
    private function optInsAmong(array $parts): array
    {
        return array_values(array_filter($parts, static fn (InlinePart $part): bool => InlinePartKind::Comment === $part->kind && 1 === preg_match(self::OPT_IN, $part->text)));
    }

    private function lineOf(InlinePart $part, string $text): int
    {
        $fromTheEnd = $part->start - strlen($text);

        return max((int) strrpos($text, "\n", $fromTheEnd), (int) strrpos($text, "\r", $fromTheEnd));
    }

    private function referenceIn(InlinePart $part): ?InlinePart
    {
        $reference = match ($part->kind) {
            InlinePartKind::Shorthand => '~\A(?<repository>[^#@]+)~',
            InlinePartKind::Address => '~\A'.self::ADDRESS.'~i',
            InlinePartKind::Autolink => '~\A<'.self::ADDRESS.'~i',
            InlinePartKind::Tag => '~\A<a\s(?:.*\s)?href\s*=\s*["\']?\s*'.self::ADDRESS.'~is',
            default => null,
        };

        if (null === $reference || !$this->isOfAnotherProject($reference, $part->text)) {
            return null;
        }

        return InlinePartKind::Address === $part->kind ? new InlinePart($part->kind, $this->linkedPartOf($part->text), $part->start) : $part;
    }

    // Without regard to case, because GitHub treats owner and repository names so.
    private function isOfAnotherProject(string $reference, string $text): bool
    {
        $matched = preg_match($reference, $text, $match);

        if (false === $matched) {
            throw TextNotRead::because(preg_last_error_msg());
        }

        return 1 === $matched && 0 !== strcasecmp($match['repository'] ?? '', $this->repository);
    }

    private function linkedPartOf(string $address): string
    {
        $linked = rtrim($address, self::AFTER_THE_ADDRESS);

        while (str_ends_with($linked, ')') && substr_count($linked, ')') > substr_count($linked, '(')) {
            $linked = rtrim(substr($linked, 0, -1), self::AFTER_THE_ADDRESS);
        }

        return $linked;
    }

    // Backticks are plain text inside an HTML block, so the reference goes into a tag there; its slashes as entities, which read the same, because the pull request text check sees no code in HTML.
    private function htmlCode(string $reference): string
    {
        return '<code>'.str_replace(['<', '>', '/'], ['&lt;', '&gt;', '&#47;'], $reference).'</code>';
    }

    // An opt-in counts for the whole row, because its cells share one line.
    private function repairedRow(string $row): string
    {
        $cells = TableRow::cellsOf($row);
        $optsIn = array_any($cells, fn (string $cell): bool => [] !== $this->optInsAmong(InlineMarkdown::partsOf($cell)));

        return $optsIn ? $row : implode('', array_map($this->repairedProse(...), $cells));
    }

    private function repairedProse(string $prose): string
    {
        $parts = InlineMarkdown::partsOf($prose);
        $references = $this->plainReferences($prose, $parts);

        if ([] === $references) {
            return $prose;
        }

        $repaired = '';
        $offset = 0;

        foreach ($this->withPartsToEscape($references, $parts) as $part) {
            $before = substr($prose, $offset, $part->start - $offset);
            $offset = $part->end();
            $escaped = $this->escaped($part);

            if (null !== $escaped) {
                $repaired .= $before.$escaped;

                continue;
            }

            $repaired .= $this->readyForCode($before, substr($repaired, -1)).$this->codeSpan($part);
            $repaired .= '`' === substr($prose, $offset, 1) ? ' ' : '';
        }

        // Read again, because a link taken apart lets the brackets around it open one, whose title may hold a backtick that paired before.
        return $this->repairedProse($repaired.substr($prose, $offset));
    }

    /**
     * @param list<InlinePart> $references
     * @param list<InlinePart> $parts
     *
     * @return list<InlinePart>
     */
    private function withPartsToEscape(array $references, array $parts): array
    {
        $changed = [...$references, ...array_filter($parts, fn (InlinePart $part): bool => null !== $this->escaped($part))];
        usort($changed, static fn (InlinePart $one, InlinePart $other): int => $one->start <=> $other->start);

        return $changed;
    }

    // A backtick without a partner, because GitHub reads only one more code span of each length after it, and a comment in a link's title, because a link taken apart is text, where it would be a comment that opts in.
    private function escaped(InlinePart $part): ?string
    {
        return match ($part->kind) {
            InlinePartKind::Backticks => str_repeat('\\`', strlen($part->text)),
            // As an entity, because an address right before it would take a backslash in.
            InlinePartKind::CommentInTarget => '&lt;'.substr($part->text, 1),
            default => null,
        };
    }

    // A link's destination and a link definition would take the code span as their address, so the one is set apart and the other's colon escaped; a backslash or a backtick right before the span would change its opening run.
    private function readyForCode(string $before, string $earlier): string
    {
        $ready = preg_replace(['/\]\((\s*)\z/', '/(\[\^[^\[\]]*\]:\s*\z)(*SKIP)(*FAIL)|\]:(\s*)\z/'], ['] ($1', ']\\\\:$2'], $before) ?? throw TextNotRead::because(preg_last_error_msg());
        $last = '' === $ready ? $earlier : substr($ready, -1);

        return in_array($last, ['`', '\\'], true) ? $ready.' ' : $ready;
    }

    private function codeSpan(InlinePart $reference): string
    {
        $code = InlinePartKind::Autolink === $reference->kind ? substr($reference->text, 1, -1) : $reference->text;
        preg_match_all('/`+/', $code, $runs);
        $taken = array_map(strlen(...), $runs[0]);
        $length = array_find(range(1, BacktickRuns::LONGEST), static fn (int $length): bool => !in_array($length, $taken, true));

        if (null === $length) {
            throw TextNotRead::because('a reference holds backtick runs of every length that could enclose it');
        }

        $fence = str_repeat('`', $length);
        $gap = str_ends_with($code, '`') ? ' ' : '';

        return $fence.$gap.$code.$gap.$fence;
    }
}
