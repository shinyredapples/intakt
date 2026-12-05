<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownSummaryReader
{
    // Because in CommonMark a closing run of hashes counts only after a space, "In short###" is another heading.
    private const string QUOTE_MARKER = '/^ {0,3}>[ \t]?/';

    private const string SUMMARY_HEADING = '/^ {0,3}#{1,6}[ \t]+In short(?:[ \t]+#*)?[ \t]*$/i';

    /**
     * @param list<int>                    $depths
     * @param list<string>                 $contents
     * @param array<int, MarkdownLineKind> $kinds
     * @param array<int, true>             $headingsInItems
     */
    public function __construct(
        private array $depths,
        private array $contents,
        private array $kinds,
        private array $headingsInItems,
        private MarkdownComments $comments,
    ) {
    }

    public function summary(): ?MarkdownSummary
    {
        foreach ($this->contents as $index => $content) {
            if ($this->isOwnHeading($index) && 1 === preg_match(self::SUMMARY_HEADING, $content)) {
                return new MarkdownSummary($this->sectionWords($index), $this->opensPageAt($index));
            }
        }

        return null;
    }

    // Because a reader sees a heading in a quote, list item, code block or comment as part of that block, only the page's own headings count.
    private function isOwnHeading(int $index): bool
    {
        return MarkdownLineKind::Heading === $this->kinds[$index]
            && 0 === $this->depths[$index]
            && !isset($this->headingsInItems[$index])
            && !$this->comments->hides($index);
    }

    private function sectionWords(int $heading): int
    {
        $level = $this->headingLevel($heading);
        $words = 0;

        foreach (array_keys(array_slice($this->kinds, $heading + 1, preserve_keys: true)) as $index) {
            // Only a heading of the page ends the section, so an oversized summary cannot hide behind a quoted heading.
            if ($this->isOwnHeading($index) && $this->headingLevel($index) <= $level) {
                break;
            }

            $words += $this->visibleWordsOfLine($index);
        }

        return $words;
    }

    private function opensPageAt(int $heading): bool
    {
        $before = array_values(array_filter(
            array_keys(array_slice($this->kinds, 0, $heading, preserve_keys: true)),
            fn (int $index): bool => !$this->isUnseen($index),
        ));

        return [] === $before || (1 === count($before) && $this->isOwnHeading($before[0]));
    }

    private function headingLevel(int $index): int
    {
        return 1 === preg_match(MarkdownLineKinds::HEADING, $this->contents[$index], $marks) ? strlen($marks[1]) : 0;
    }

    // Because summary text is what a reader sees, headings, code and comments hold none of its words.
    private function visibleWordsOfLine(int $index): int
    {
        $kind = $this->kinds[$index];

        if (!$this->comments->hides($index) && in_array($kind, [MarkdownLineKind::Code, MarkdownLineKind::Heading], true)) {
            return 0;
        }

        $text = $this->comments->visible($index);

        if (MarkdownLineKind::ListItem !== $kind) {
            return new MarkdownWords()->in($text);
        }

        $text = $this->withoutContainerMarkers(new MarkdownListIndents()->afterMarkers($text));

        return 1 === preg_match(MarkdownLineKinds::HEADING, $text) ? 0 : new MarkdownWords()->in($text);
    }

    // Because "- > - ### Detail" holds a heading inside items and quotes in any nesting, every list and quote marker at the start of the line goes before the heading check.
    private function withoutContainerMarkers(string $text): string
    {
        if (1 !== preg_match(self::QUOTE_MARKER, $text, $marker)) {
            return $text;
        }

        $rest = substr($text, strlen($marker[0]));
        $atMarker = (string) preg_replace('/^ {0,3}/', '', $rest);

        return $this->withoutContainerMarkers(new MarkdownListIndents()->startsANestedItem($atMarker) ? new MarkdownListIndents()->afterMarkers($atMarker) : $rest);
    }

    // Because a reader sees nothing of a blank or comment-only line but sees a code block even when it is blanked here, only code stays in the way.
    private function isUnseen(int $index): bool
    {
        return (MarkdownLineKind::Code !== $this->kinds[$index] || $this->comments->hides($index)) && '' === trim($this->comments->visible($index));
    }
}
