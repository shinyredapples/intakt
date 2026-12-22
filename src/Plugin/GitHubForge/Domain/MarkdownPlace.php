<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Where a line of Markdown stands, read line by line as CommonMark and GitHub's tables do, because a backtick pairs only inside its own block. In doubt a line counts as prose, because a needless pair of backticks only shows and a missed reference links.
#[Exclude]
final readonly class MarkdownPlace
{
    private const string QUOTE = '/^ {0,3}>[ \t]?/';
    private const string LIST_ITEM = '/^( {0,3}(?:[-*+]|(\d{1,9})[.)]))(?:([ \t]+)(.*)|)$/s';
    private const string FENCE = '/^ {0,3}(`{3,}(?=[^`]*$)|~{3,})/';
    private const string HEADING_OR_BREAK = '/^ {0,3}(?:#{1,6}(?:[ \t]|$)|([-*_])(?:[ \t]*\1){2,}[ \t]*$)/';
    private const string SETEXT_UNDERLINE = '/^ {0,3}(?:=+|-+)[ \t]*$/';
    private const int INDENTED_CODE = 4;

    private function __construct(
        public MarkdownLine $kind,
        private int $quotes,
        private ItemColumns $items,
        private string $fence = '',
        private ?HtmlBlock $html = null,
        public int $linesBefore = 0,
    ) {
    }

    public static function atTheStart(): self
    {
        return new self(MarkdownLine::Blank, 0, new ItemColumns());
    }

    public function after(string $line, string $next): self
    {
        $isVerbatim = '' !== $this->fence || true === $this->html?->isOpen;
        // A ">" past the depth of an open fence or HTML block stays, because it is the block's content.
        [$quotes, $content] = $this->unquoted(rtrim($line, "\r\n"), $isVerbatim ? $this->quotes : PHP_INT_MAX);

        if ($quotes !== $this->quotes) {
            return $this->atAnotherDepth($quotes, $content, $next);
        }

        return $isVerbatim && $this->items->holding($content)->areThoseOf($this->items) ? $this->inTheOpenBlock($content) : $this->read($content, $next);
    }

    /**
     * @return array{int, string}
     */
    private function unquoted(string $line, int $deepest): array
    {
        $depth = 0;

        while ($depth < $deepest && 1 === preg_match(self::QUOTE, $line, $marker)) {
            $line = substr($line, strlen($marker[0]));
            ++$depth;
        }

        return [$depth, $line];
    }

    // Text right after a quoted paragraph continues it, because its marker may be left out (https://spec.commonmark.org/0.31.2/#lazy-continuation-line).
    private function atAnotherDepth(int $quotes, string $content, string $next): self
    {
        $read = new self(MarkdownLine::Blank, $quotes, new ItemColumns())->read($content, $next);
        $isLazy = $quotes < $this->quotes && MarkdownLine::Paragraph === $this->kind && MarkdownLine::Paragraph === $read->kind && 0 === $read->items->innermost();

        return $isLazy ? $this->continued() : $read;
    }

    private function inTheOpenBlock(string $content): self
    {
        if ('' === $this->fence) {
            return clone($this->continued(), ['html' => $this->html?->after($content)]);
        }

        // A longer run of the same character closes the fence too (https://spec.commonmark.org/0.31.2/#fenced-code-blocks).
        $closing = '/^ {0,3}'.$this->fence.$this->fence[0].'*[ \t]*$/';

        return clone($this->continued(), ['fence' => 1 === preg_match($closing, $this->items->textOf($content)) ? '' : $this->fence]);
    }

    private function read(string $content, string $next): self
    {
        if ('' === trim($content)) {
            return new self(MarkdownLine::Blank, $this->quotes, $this->items);
        }

        $items = $this->items->holding($content);
        $text = $items->textOf($content);

        if (MarkdownLine::Paragraph === $this->kind && $items->areThoseOf($this->items) && 1 === preg_match(self::SETEXT_UNDERLINE, $text)) {
            return clone($this->continued(), ['kind' => MarkdownLine::Alone]);
        }

        if ($this->startsAnItem($text, $items)) {
            return $this->firstLineOfAnItem($text, $items, $next);
        }

        return $this->ownBlock($text, $items) ?? $this->tableRow($text, $items, $next) ?? $this->prose($text, $items);
    }

    private function continued(): self
    {
        return clone($this, ['linesBefore' => $this->linesBefore + 1]);
    }

    // Only an item with text, numbered 1 when ordered, interrupts a paragraph (https://spec.commonmark.org/0.31.2/#list-items), while a marker left of the open item's text starts the next item.
    private function startsAnItem(string $text, ItemColumns $items): bool
    {
        if (1 !== preg_match(self::LIST_ITEM, $text, $item) || 1 === preg_match(self::HEADING_OR_BREAK, $text)) {
            return false;
        }

        return MarkdownLine::Paragraph !== $this->kind || !$items->areThoseOf($this->items) || ('' !== ($item[4] ?? '') && in_array($item[2], ['', '1'], true));
    }

    private function firstLineOfAnItem(string $text, ItemColumns $items, string $next): self
    {
        preg_match(self::LIST_ITEM, $text, $item);
        $gap = strlen(str_replace("\t", '    ', $item[3] ?? ''));
        // One column after the marker, because a wider gap is indented code in the item (https://spec.commonmark.org/0.31.2/#list-items).
        $gapOfTheItem = $gap > self::INDENTED_CODE || '' === ($item[4] ?? '') ? 1 : $gap;
        $inside = $items->with(strlen($item[1] ?? '') + $gapOfTheItem);

        // Read at the item's own column, because the item's text may start a fence, a table or another item.
        return new self(MarkdownLine::Blank, $this->quotes, $inside)->read(str_repeat(' ', $inside->innermost() + max(0, $gap - $gapOfTheItem)).($item[4] ?? ''), $next);
    }

    private function ownBlock(string $text, ItemColumns $items): ?self
    {
        if (1 === preg_match(self::FENCE, $text, $fence)) {
            return new self(MarkdownLine::Code, $this->quotes, $items, $fence[1]);
        }

        $html = HtmlBlock::openedBy($text, $this->kind);

        if ($html instanceof HtmlBlock) {
            return new self(MarkdownLine::Html, $this->quotes, $items, '', $html);
        }

        return 1 === preg_match(self::HEADING_OR_BREAK, $text) ? new self(MarkdownLine::Alone, $this->quotes, $items) : null;
    }

    // Rows without a "|" too, because GitHub ends a table only at a blank line or another block.
    private function tableRow(string $text, ItemColumns $items, string $next): ?self
    {
        return MarkdownLine::Row === $this->kind || TableRow::isHeader($text, $next) ? new self(MarkdownLine::Row, $this->quotes, $items) : null;
    }

    // A paragraph's next line stays in its item at any indent (https://spec.commonmark.org/0.31.2/#lazy-continuation-line).
    private function prose(string $text, ItemColumns $items): self
    {
        if (MarkdownLine::Paragraph === $this->kind) {
            return $this->continued();
        }

        return new self(strspn($text, ' ') < self::INDENTED_CODE ? MarkdownLine::Paragraph : MarkdownLine::Alone, $this->quotes, $items);
    }
}
