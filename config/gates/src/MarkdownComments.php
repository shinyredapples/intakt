<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownComments
{
    // Because in CommonMark a "<!--" left open hides the lines up to the one holding "-->", whether it starts an HTML block or sits inline after prose or a list marker.
    private const string START = '<!--';

    // Searched from the "<!", because "<!-->" and "<!--->" are closed comments in CommonMark.
    private const string CLOSED_COMMENT = '/<!--(?:-?>|.*?-->)/';

    private const string END = '-->';

    /** @var array<int, string> */
    private array $visible;

    /** @var array<int, bool> */
    private array $hidden;

    /** @var array<int, bool> */
    private array $endsBeforeBlank;

    /**
     * @param list<string>                 $contents
     * @param array<int, MarkdownLineKind> $kinds
     * @param list<int>                    $depths
     * @param list<int>                    $itemColumns
     * @param list<string>                 $lines
     */
    public function __construct(
        private array $contents,
        private array $kinds,
        private array $depths,
        private array $itemColumns,
        private array $lines,
    ) {
        $this->endsBeforeBlank = $this->endsBeforeBlank($contents);
        $visible = [];
        $hidden = [];
        $comment = [false, false, 0, 0, 0];

        foreach ($contents as $index => $text) {
            $inside = $this->continues($comment, $index);
            $rest = $inside ? $this->afterEnd($text) : $this->shown($index);
            [$visible[$index], $comment] = null === $rest ? ['', $comment] : $this->outside($rest, $index, $comment);
            $hidden[$index] = $inside;
        }

        $this->visible = $visible;
        $this->hidden = $hidden;
    }

    public function visible(int $index): string
    {
        return $this->visible[$index] ?? '';
    }

    public function hides(int $index): bool
    {
        return $this->hidden[$index] ?? false;
    }

    // Read once from the last line up, so each opener looks up its answer instead of reading the rest of the page again.
    /**
     * @param list<string> $contents
     *
     * @return array<int, bool>
     */
    private function endsBeforeBlank(array $contents): array
    {
        $ends = [];
        $next = false;

        for ($index = count($contents) - 1; $index >= 0; --$index) {
            $text = $contents[$index];
            $next = '' !== trim($text) && !$this->endsAParagraph($index) && (str_contains($text, self::END) || $next);
            $ends[$index] = $next;
        }

        return $ends;
    }

    // Because a heading, a setext underline, a thematic break, a list item with text and a new quote each end the paragraph before them, a "<!--" left open in that paragraph is plain text and the "-->" after such a line closes nothing.
    private function endsAParagraph(int $index): bool
    {
        $indents = new MarkdownListIndents();
        $content = $indents->outdented($this->contents[$index], $this->itemColumns[$index] ?? 0);

        return 1 === preg_match(MarkdownLineKinds::HEADING, $content)
            || 1 === preg_match(MarkdownLineKinds::THEMATIC_BREAK, $content)
            || 1 === preg_match(MarkdownSetextHeadings::UNDERLINE, $content)
            || $indents->startsItem($content, MarkdownLineKind::Prose, [])
            || $this->depths[$index] > ($this->depths[$index - 1] ?? 0);
    }

    // An HTML block takes no lazy continuation, so it ends where its quote or list item ends; a comment that opened after text stays in its paragraph.
    /**
     * @param array{bool, bool, int, int, int} $comment
     */
    private function continues(array $comment, int $index): bool
    {
        [$open, $inline, $depth] = $comment;

        return $open && ($inline || ($this->depths[$index] >= $depth && $this->staysInItem($comment, $index)));
    }

    // Because a comment in a quote inside an item goes on only on lines that stay in the item and repeat the quote's markers, those markers are counted from the item's content.
    /**
     * @param array{bool, bool, int, int, int} $comment
     */
    private function staysInItem(array $comment, int $index): bool
    {
        [, , $depth, $column, $quotes] = $comment;
        $text = $this->atDepth($index, $depth);

        if ('' === trim($text)) {
            return 0 === $quotes;
        }

        $indents = new MarkdownListIndents();

        return $indents->indent($text) >= $column && $indents->afterQuotes($indents->outdented($text, $column))[0] >= $quotes;
    }

    // Because the page strips every ">" it can before an indent is read, the line is measured with only the quotes that hold the comment's item stripped.
    private function atDepth(int $index, int $depth): string
    {
        $line = $this->lines[$index] ?? '';

        for ($quote = 0; $quote < $depth && 1 === preg_match(MarkdownPage::QUOTE_MARKER, $line, $marker); ++$quote) {
            $line = substr($line, strlen($marker[0]));
        }

        return rtrim($line);
    }

    private function afterEnd(string $text): ?string
    {
        $end = strpos($text, self::END);

        return false === $end ? null : substr($text, $end + strlen(self::END));
    }

    private function shown(int $index): string
    {
        return MarkdownLineKind::Code === $this->kinds[$index] ? '' : $this->contents[$index];
    }

    // The rest after "-->" is read like any line outside a comment, so a second comment opened on the closing line is tracked too.
    /**
     * @param array{bool, bool, int, int, int} $closed
     *
     * @return array{string, array{bool, bool, int, int, int}}
     */
    private function outside(string $text, int $index, array $closed): array
    {
        $column = $this->itemColumns[$index] ?? 0;
        $continues = $this->continues($closed, $index);
        $line = $text;
        $text = $this->withoutClosed($text);
        $before = $this->beforeStart($text);
        [$quotes, $after] = $this->withoutMarkers($before, $index, $column);
        // Because an ATX heading ends at its newline, a "<!--" left open on it hides no line below it; a line that starts with a comment is no heading.
        $onHeading = !$continues && 1 === preg_match(MarkdownLineKinds::HEADING, $this->withoutMarkers($this->beforeStart($line), $index, $column)[1]);
        $inline = ($continues && $closed[1]) || '' !== trim($after);
        $open = $before !== $text && !$onHeading && (!$inline || $this->endsInParagraph($index));

        return [$open ? $before : $text, [$open, $inline, $this->depths[$index], $column, $quotes]];
    }

    private function withoutClosed(string $text): string
    {
        return preg_replace(self::CLOSED_COMMENT, '', $text) ?? $text;
    }

    private function beforeStart(string $text): string
    {
        $start = strpos($text, self::START);

        return false === $start ? $text : substr($text, 0, $start);
    }

    // Because a "<!--" right after list and quote markers starts an HTML block in the innermost item or quote, the markers are no text before it.
    /**
     * @return array{int, string}
     */
    private function withoutMarkers(string $before, int $index, int $column): array
    {
        $indents = new MarkdownListIndents();

        return match (true) {
            MarkdownLineKind::ListItem === $this->kinds[$index] => $indents->afterQuotes($indents->afterMarkers($before)),
            0 < $column && $indents->indent($before) >= $column => $indents->afterQuotes($indents->outdented($before, $column)),
            default => [0, $before],
        };
    }

    // Because an inline comment cannot cross a paragraph break, a "<!--" after text with a blank line before any "-->" is plain text and hides nothing.
    private function endsInParagraph(int $opener): bool
    {
        return $this->endsBeforeBlank[$opener + 1] ?? false;
    }
}
