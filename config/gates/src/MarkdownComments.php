<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownComments
{
    // Because in CommonMark a "<!--" left open hides the lines up to the one holding "-->", whether it starts an HTML block or sits inline after prose or a list marker.
    private const string START = '<!--';

    private const string CLOSED_COMMENT = '/<!--.*?-->/';

    private const string END = '-->';

    /** @var array<int, string> */
    private array $visible;

    /** @var array<int, bool> */
    private array $hidden;

    /**
     * @param list<string>                 $contents
     * @param array<int, MarkdownLineKind> $kinds
     * @param list<int>                    $depths
     * @param list<int>                    $itemColumns
     */
    public function __construct(
        private array $contents,
        private array $kinds,
        private array $depths,
        private array $itemColumns,
    ) {
        $visible = [];
        $hidden = [];
        $comment = [false, false, 0, 0];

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

    // An HTML block takes no lazy continuation, so it ends where its quote or list item ends; a comment that opened after text stays in its paragraph.
    /**
     * @param array{bool, bool, int, int} $comment
     */
    private function continues(array $comment, int $index): bool
    {
        [$open, $inline, $depth, $column] = $comment;

        return $open && ($inline || ($this->depths[$index] >= $depth && !$this->leavesItem($index, $column)));
    }

    private function leavesItem(int $index, int $column): bool
    {
        $text = $this->contents[$index];

        return '' !== trim($text) && new MarkdownListIndents()->indent($text) < $column;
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
     * @param array{bool, bool, int, int} $closed
     *
     * @return array{string, array{bool, bool, int, int}}
     */
    private function outside(string $text, int $index, array $closed): array
    {
        $text = $this->withoutClosed($text);
        $before = $this->beforeStart($text);
        $inline = ($this->continues($closed, $index) && $closed[1]) || '' !== trim($this->withoutMarker($before, $this->kinds[$index]));
        $open = $before !== $text && (!$inline || $this->endsInParagraph($index));

        return [$open ? $before : $text, [$open, $inline, $this->depths[$index], $this->itemColumns[$index] ?? 0]];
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

    // Because a "<!--" right after a list marker starts an HTML block in the item, the marker is no text before it.
    private function withoutMarker(string $before, MarkdownLineKind $kind): string
    {
        return MarkdownLineKind::ListItem === $kind ? (preg_replace(MarkdownLineKinds::LIST_ITEM, '', $before) ?? $before) : $before;
    }

    // Because an inline comment cannot cross a paragraph break, a "<!--" after text with a blank line before any "-->" is plain text and hides nothing.
    private function endsInParagraph(int $opener): bool
    {
        foreach (array_slice($this->contents, $opener + 1) as $text) {
            if ('' === trim($text)) {
                return false;
            }

            if (str_contains($text, self::END)) {
                return true;
            }
        }

        return false;
    }
}
