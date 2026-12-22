<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use NoDiscard;

// A plain reference to another project's issue, pull request or commit puts an entry on that project's timeline that no later edit removes, so it is put in code before the text is posted. The rules are those of the `commits` gate (`Intakt\Gates\OtherProjectReferences`), which the application cannot call because the image holds no gates; OtherProjectLinksTest holds the two together.
final readonly class OtherProjectLinks
{
    private const string OPT_IN = '/\A<!--\s*upstream-link:\s*(?!-->)\S/';
    private const string ADDRESS = '(?:https?://)?(?:www\.)?github\.com/(?<repository>'.InlineMarkdown::REPOSITORY.')/(?:(?:issues|pull)/\d+|commit/[0-9a-f]{7,40})';
    // The end GitHub leaves out of a link it makes from a plain address (https://github.github.com/gfm/#extended-autolink-path-validation).
    private const string AFTER_THE_ADDRESS = '?!.,:*_~\'"';

    // The repository the text is written to, as `owner/name`.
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

    // The parts that link another project, each cut to what the link is made from, without those on a line that opts in.
    /**
     * @param list<InlinePart> $parts
     *
     * @return list<InlinePart>
     */
    private function plainReferences(string $text, array $parts): array
    {
        $optIns = array_filter($parts, static fn (InlinePart $part): bool => InlinePartKind::Comment === $part->kind && 1 === preg_match(self::OPT_IN, $part->text));
        $linesOptedIn = array_map(fn (InlinePart $optIn): int => $this->lineOf($optIn, $text), $optIns);
        $references = array_filter(array_map($this->referenceIn(...), $parts));

        return array_values(array_filter($references, fn (InlinePart $reference): bool => !in_array($this->lineOf($reference, $text), $linesOptedIn, true)));
    }

    private function lineOf(InlinePart $part, string $text): int
    {
        $before = substr($text, 0, $part->start);

        return max(array_map(static fn (string $end): int => strrpos($before, $end) ?: -1, ["\n", "\r"]));
    }

    private function referenceIn(InlinePart $part): ?InlinePart
    {
        return match ($part->kind) {
            InlinePartKind::Shorthand => $this->isOfAnotherProject('~\A(?<repository>[^#@]+)~', $part->text) ? $part : null,
            InlinePartKind::Address => $this->isOfAnotherProject('~\A'.self::ADDRESS.'~i', $part->text) ? new InlinePart($part->kind, $this->linkedPartOf($part->text), $part->start) : null,
            InlinePartKind::Autolink => $this->isOfAnotherProject('~\A<'.self::ADDRESS.'~i', $part->text) ? $part : null,
            InlinePartKind::Tag => $this->isOfAnotherProject('~\A<a\s(?:.*\s)?href\s*=\s*["\']?\s*'.self::ADDRESS.'~is', $part->text) ? $part : null,
            default => null,
        };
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

    private function repairedProse(string $prose): string
    {
        $repaired = '';
        $offset = 0;
        $parts = InlineMarkdown::partsOf($prose);
        $unpaired = array_filter($parts, static fn (InlinePart $part): bool => InlinePartKind::Backticks === $part->kind);

        foreach ($this->plainReferences($prose, $parts) as $reference) {
            // A code span as long as an earlier run without a partner would close at that run instead.
            $taken = array_map(static fn (InlinePart $run): int => $run->start < $reference->start ? strlen($run->text) : 0, $unpaired);
            $repaired = $this->readyForCode($repaired.substr($prose, $offset, $reference->start - $offset)).$this->codeSpan($reference, $taken);
            $offset = $reference->end();
            $repaired .= '`' === substr($prose, $offset, 1) ? ' ' : '';
        }

        return $repaired.substr($prose, $offset);
    }

    // A link's destination and a link definition would take the code span as their address, so the one is set apart and the other's bracket escaped; a backslash or a backtick right before the span would change its opening run.
    private function readyForCode(string $before): string
    {
        $before = preg_replace(['/\]\((\s*)\z/', '/(?<!\\\\)\[([^\[\]^][^\[\]]*\]:\s*)\z/'], ['] ($1', '\\\\[$1'], $before) ?? throw TextNotRead::because(preg_last_error_msg());

        return str_ends_with($before, '`') || str_ends_with($before, '\\') ? $before.' ' : $before;
    }

    /**
     * @param array<int> $taken
     */
    private function codeSpan(InlinePart $reference, array $taken): string
    {
        $code = InlinePartKind::Autolink === $reference->kind ? substr($reference->text, 1, -1) : $reference->text;
        preg_match_all('/`+/', $code, $runs);
        $taken = [...$taken, ...array_map(strlen(...), $runs[0])];
        $length = array_find(range(1, count($taken) + 1), static fn (int $length): bool => !in_array($length, $taken, true)) ?? 1;
        $fence = str_repeat('`', $length);
        $gap = str_ends_with($code, '`') ? ' ' : '';

        return $fence.$gap.$code.$gap.$fence;
    }
}
