<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownSetextHeadings
{
    public const string UNDERLINE = '/^ {0,3}(=+|-+)[ \t]*$/';

    /** @var array<int, true> */
    private array $text;

    /** @var array<int, int> */
    private array $levels;

    // Because a "===" or "---" right under a paragraph makes it a heading only in the quote or list item that holds the paragraph, each paragraph remembers its containers and the underline is read inside them.
    /**
     * @param list<string>                 $lines
     * @param array<int, MarkdownLineKind> $kinds
     */
    public function __construct(
        private array $lines,
        private array $kinds,
        private MarkdownComments $comments,
    ) {
        $text = [];
        $levels = [];
        $open = [];
        $start = null;

        foreach (array_keys($lines) as $index) {
            $level = $this->underlineLevel($index, $open, $start);
            $text += $this->headingLines($start, $index, $level);
            $levels += [] === $open && null !== $level ? [$index => $level] : [];
            [$open, $start] = null === $level ? $this->paragraphAfter($index, $open, $start) : [$open, null];
        }

        $this->text = $text;
        $this->levels = $levels;
    }

    public function holdsHeadingText(int $index): bool
    {
        return isset($this->text[$index]);
    }

    // Only a setext heading of the page itself has a level, because a heading in a quote or list item ends no section.
    public function levelOfPageHeading(int $index): ?int
    {
        return $this->levels[$index] ?? null;
    }

    /**
     * @param list<int|null> $open
     */
    private function underlineLevel(int $index, array $open, ?int $start): ?int
    {
        if (null === $start || $this->comments->hides($index) || MarkdownLineKind::Code === $this->kinds[$index]) {
            return null;
        }

        [$kept, $content] = new MarkdownContainers()->kept($this->lines[$index], $open);

        // An underline that leaves a quote or an item of its paragraph is lazy text or a thematic break, so only one inside all of them counts.
        if (count($kept) !== count($open) || 1 !== preg_match(self::UNDERLINE, $content, $underline)) {
            return null;
        }

        return '=' === $underline[1][0] ? 1 : 2;
    }

    /**
     * @return array<int, true>
     */
    private function headingLines(?int $start, int $underline, ?int $level): array
    {
        return null === $start || null === $level ? [] : array_fill($start, $underline - $start, true);
    }

    /**
     * @param list<int|null> $open
     *
     * @return array{list<int|null>, int|null}
     */
    private function paragraphAfter(int $index, array $open, ?int $start): array
    {
        if (null !== $start && $this->continuesParagraph($index, $open)) {
            return [$open, $start];
        }

        // Because a comment holds no Markdown, its lines open and close no quote or item.
        [$open, $content] = $this->comments->hides($index) ? [$open, ''] : new MarkdownContainers()->entered($this->lines[$index], $open);

        return [$open, $this->isParagraphText($index, $content) ? $index : null];
    }

    // Because CommonMark lets a plain line continue a paragraph also from outside its quote or item, only a new quote or another kind of line ends it.
    /**
     * @param list<int|null> $open
     */
    private function continuesParagraph(int $index, array $open): bool
    {
        if (MarkdownLineKind::Prose !== $this->kinds[$index] || $this->comments->hides($index) || '' === trim($this->comments->visible($index))) {
            return false;
        }

        [, $content] = new MarkdownContainers()->kept($this->lines[$index], $open);

        return 0 === preg_match(MarkdownPage::QUOTE_MARKER, $content);
    }

    private function isParagraphText(int $index, string $content): bool
    {
        return $this->kinds[$index]->isText()
            && '' !== trim($content)
            && '' !== trim($this->comments->visible($index))
            && 0 === preg_match(MarkdownLineKinds::HEADING, $content);
    }
}
