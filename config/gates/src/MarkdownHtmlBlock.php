<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because CommonMark reads every line of an HTML block as raw HTML, a fence marker, a quote marker or a backtick inside one opens nothing, and every pass reads that state here.
final readonly class MarkdownHtmlBlock
{
    private const string START = '/^( {0,3}((?:[-+*]|\d{1,9}[.)])[ \t]+)?)';
    private const string COMMENT = '<!--/';
    private const string ELEMENT = '<\/?[A-Za-z][A-Za-z0-9-]*(?:[\s\/>]|$)/';
    private const string COMMENT_CLOSING = '-->';

    private function __construct(
        private MarkdownHtmlKind $kind,
        private int $column,
    ) {
    }

    public static function outside(): self
    {
        return new self(MarkdownHtmlKind::None, 0);
    }

    public static function startsAt(string $line): bool
    {
        return 1 === preg_match(self::START.self::COMMENT, $line) || 1 === preg_match(self::START.self::ELEMENT, $line);
    }

    public function isOpen(): bool
    {
        return MarkdownHtmlKind::None !== $this->kind;
    }

    // Because an element block's backticks are literal text, GitHub still links a reference between them.
    public function isAnElementBlock(): bool
    {
        return MarkdownHtmlKind::Element === $this->kind;
    }

    // Because a block opened in a list item ends with that item, a line indented less than the block's opening ends it, and that line is read anew.
    public function holds(string $line): bool
    {
        return $this->isOpen() && ('' === trim($line) || strspn($line, ' ') >= $this->column);
    }

    public function after(string $line): self
    {
        if (!$this->holds($line)) {
            return $this->opened($line);
        }

        // Because a comment block runs to "-->" across blank lines and an element block runs to the next blank line, each ends by its own rule.
        $closes = MarkdownHtmlKind::Comment === $this->kind ? str_contains($line, self::COMMENT_CLOSING) : '' === trim($line);

        return $closes ? self::outside() : $this;
    }

    private function opened(string $line): self
    {
        if (1 === preg_match(self::START.self::COMMENT, $line, $opening)) {
            // Because CommonMark closes "<!-->" and "<!--->" at once, the closing is searched from the opener's own dashes.
            $closes = str_contains(substr($line, strlen($opening[0]) - 2), self::COMMENT_CLOSING);

            // Because a comment opened on a list item's continuation line ends with that item, and that line reads like an indented one outside a list, a comment block ends at a line indented less than its opener; outside a list that reports more, never less.
            return $closes ? self::outside() : new self(MarkdownHtmlKind::Comment, strlen($opening[1]));
        }

        // Because a pattern that cannot read the line must not hide what follows, only a matched start opens an element block.
        return 1 === preg_match(self::START.self::ELEMENT, $line, $opening) ? new self(MarkdownHtmlKind::Element, self::columnOf($opening)) : self::outside();
    }

    // Because up to three spaces before a block outside a list item are no container, such a block also holds the unindented lines after it.
    /**
     * @param array<array-key, string> $opening
     */
    private static function columnOf(array $opening): int
    {
        return '' === ($opening[2] ?? '') ? 0 : strlen($opening[1]);
    }
}
