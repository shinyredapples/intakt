<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownSummaryReader
{
    // Because in CommonMark a closing run of hashes counts only after a space, "In short###" is another heading.
    private const string SUMMARY_HEADING = '/^ {0,3}#{1,6}[ \t]+In short(?:[ \t]+#*)?[ \t]*$/i';

    private const string SETEXT_UNDERLINE = '/^ {0,3}(=+|-+)[ \t]*$/';

    /** @var array<int, true> */
    private array $setextText;

    /** @var array<int, int> */
    private array $setextLevels;

    /**
     * @param list<int>                    $depths
     * @param list<string>                 $contents
     * @param array<int, MarkdownLineKind> $kinds
     * @param array<int, true>             $headingsInItems
     * @param list<int>                    $itemColumns
     */
    public function __construct(
        private array $depths,
        private array $contents,
        private array $kinds,
        private array $headingsInItems,
        private MarkdownComments $comments,
        private array $itemColumns,
    ) {
        [$this->setextText, $this->setextLevels] = $this->setextHeadings();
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

    // Because a "===" or "---" under a paragraph of the page makes that paragraph a heading, its lines hold no summary words and its underline may end the section.
    /**
     * @return array{array<int, true>, array<int, int>}
     */
    private function setextHeadings(): array
    {
        $text = [];
        $levels = [];
        $paragraph = [];

        foreach (array_keys($this->kinds) as $index) {
            $level = [] === $paragraph ? null : $this->setextLevel($index);

            if (null !== $level) {
                $levels[$index] = $level;
                $text += array_fill_keys($paragraph, true);
            }

            $paragraph = null === $level && $this->isOwnProse($index) ? [...$paragraph, $index] : [];
        }

        return [$text, $levels];
    }

    private function setextLevel(int $index): ?int
    {
        if (0 !== $this->depths[$index] || $this->comments->hides($index) || 1 !== preg_match(self::SETEXT_UNDERLINE, $this->contents[$index], $line)) {
            return null;
        }

        return '=' === $line[1][0] ? 1 : 2;
    }

    private function isOwnProse(int $index): bool
    {
        return MarkdownLineKind::Prose === $this->kinds[$index]
            && 0 === $this->depths[$index]
            && 0 === ($this->itemColumns[$index] ?? 0)
            && !$this->comments->hides($index)
            && '' !== trim($this->comments->visible($index));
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
        $open = [];

        foreach (array_keys(array_slice($this->kinds, $heading + 1, preserve_keys: true)) as $index) {
            if ($this->endsSection($index, $level)) {
                break;
            }

            [$lineWords, $open] = $this->visibleWordsOfLine($index, $open);
            $words += isset($this->setextText[$index]) ? 0 : $lineWords;
        }

        return $words;
    }

    private function headingLevel(int $index): int
    {
        return 1 === preg_match(MarkdownLineKinds::HEADING, $this->contents[$index], $marks) ? strlen($marks[1]) : 0;
    }

    // Only a heading of the page ends the section, so an oversized summary cannot hide behind a quoted heading; a setext heading of the page counts like an ATX one.
    private function endsSection(int $index, int $level): bool
    {
        return ($this->isOwnHeading($index) && $this->headingLevel($index) <= $level) || ($this->setextLevels[$index] ?? PHP_INT_MAX) <= $level;
    }

    // Because summary text is what a reader sees, headings, code and comments hold none of its words; the quotes and items opened inside an item carry over to the next line.
    /**
     * @param list<int|null> $open
     *
     * @return array{int, list<int|null>}
     */
    private function visibleWordsOfLine(int $index, array $open): array
    {
        $kind = $this->kinds[$index];
        $text = $this->comments->visible($index);

        if ('' === trim($text) || (!$this->comments->hides($index) && in_array($kind, [MarkdownLineKind::Code, MarkdownLineKind::Heading], true))) {
            return [0, $open];
        }

        $indents = new MarkdownListIndents();
        $column = $this->itemColumns[$index] ?? 0;

        // Because a quote or item indented to an open item's content sits in that item, "    > ### Detail" under a wide item holds a heading too.
        [$inItem, $open] = match (true) {
            MarkdownLineKind::ListItem === $kind => [$indents->afterMarker($text), []],
            0 < $column && $indents->indent($text) >= $column => [$indents->outdented($text, $column), $open],
            default => [null, []],
        };

        if (null === $inItem) {
            return [new MarkdownWords()->in($text), []];
        }

        [$open, $text] = new MarkdownContainers()->entered($inItem, $open);

        return [1 === preg_match(MarkdownLineKinds::HEADING, $text) ? 0 : new MarkdownWords()->in($text), $open];
    }

    private function opensPageAt(int $heading): bool
    {
        $before = array_values(array_filter(
            array_keys(array_slice($this->kinds, 0, $heading, preserve_keys: true)),
            fn (int $index): bool => !$this->isUnseen($index),
        ));

        return [] === $before || (1 === count($before) && $this->isOwnHeading($before[0]));
    }

    // Because a reader sees nothing of a blank or comment-only line but sees a code block even when it is blanked here, only code stays in the way.
    private function isUnseen(int $index): bool
    {
        return (MarkdownLineKind::Code !== $this->kinds[$index] || $this->comments->hides($index)) && '' === trim($this->comments->visible($index));
    }
}
