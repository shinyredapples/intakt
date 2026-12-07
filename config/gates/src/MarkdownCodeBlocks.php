<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownCodeBlocks
{
    private const string COMMENT_START = '/^ {0,3}<!--(.*)$/';

    private const string COMMENT_OPEN = '<!--';

    private const string COMMENT_END = '-->';

    public function __construct(
        private FencedCodeBlocks $fences,
        private MarkdownListIndents $indents,
    ) {
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    public function blanked(array $lines): array
    {
        $position = new MarkdownFencePosition([], null, MarkdownLineKind::Blank);

        foreach ($lines as $index => $line) {
            $position = $this->after($line, $position);
            // A fence opened on a list marker still starts that item, so the marker stays for the list reading.
            $lines[$index] = MarkdownLineKind::Code === $position->kind ? ($position->opensItem ? $this->indents->marker($line) : '') : $line;
        }

        return $lines;
    }

    private function after(string $line, MarkdownFencePosition $before): MarkdownFencePosition
    {
        $inComment = $before->inComment ? $this->insideComment($line, $before) : null;

        if ($inComment instanceof MarkdownFencePosition) {
            return $inComment;
        }

        $open = '' === trim($line) ? $before->lists : $this->indents->within($before->lists, $this->indents->indent($line));

        // CommonMark ends an item at a line indented less than its content, so a fence the item holds ends there too.
        if (null !== $before->fence && count($open) === count($before->lists)) {
            return new MarkdownFencePosition($open, $this->fences->fenceAfter($this->indents->outdented($line, $this->indents->innermost($open)), $before->fence), MarkdownLineKind::Code);
        }

        return $this->startsAListItem($line, $before) ? $this->item($line, $open) : $this->opening($line, $before, $open);
    }

    private function insideComment(string $line, MarkdownFencePosition $before): ?MarkdownFencePosition
    {
        // A comment reopened after "-->" starts no HTML block in CommonMark, so it holds only up to the next blank line, where Markdown is read again.
        if ($before->reopened && '' === trim($line)) {
            return new MarkdownFencePosition($before->lists, null, MarkdownLineKind::Blank);
        }

        // An HTML comment block holds no Markdown up to its "-->", so a fence inside it opens no code block.
        if ($this->leavesItsItem($line, $before->lists)) {
            return null;
        }

        $position = $this->inComment($before->lists, MarkdownLineKind::Blank, $line);

        return $before->reopened && $position->inComment ? new MarkdownFencePosition($before->lists, null, MarkdownLineKind::Blank, true, reopened: true) : $position;
    }

    /**
     * @param list<int> $lists
     */
    private function leavesItsItem(string $line, array $lists): bool
    {
        // An HTML block takes no lazy line, so a comment opened in an item ends with the item at a line indented less than its content.
        return '' !== trim($line) && $this->indents->indent($line) < $this->indents->innermost($lists);
    }

    /**
     * @param list<int> $lists
     */
    private function inComment(array $lists, MarkdownLineKind $kind, string $inside): MarkdownFencePosition
    {
        $open = $this->staysOpen($inside);

        return new MarkdownFencePosition($lists, null, $kind, $open, reopened: $open && str_contains($inside, self::COMMENT_END));
    }

    // Because the rest after "-->" reads like a line outside a comment, "--> <!--" and "<!-- a --> <!--" leave a comment open.
    private function staysOpen(string $inside): bool
    {
        $end = strpos($inside, self::COMMENT_END);

        return false === $end || $this->opensAgain(substr($inside, $end + strlen(self::COMMENT_END)));
    }

    private function opensAgain(string $outside): bool
    {
        $start = strpos($outside, self::COMMENT_OPEN);

        return false !== $start && $this->staysOpen(substr($outside, $start + strlen(self::COMMENT_OPEN)));
    }

    private function startsAListItem(string $line, MarkdownFencePosition $before): bool
    {
        return 0 === preg_match(MarkdownLineKinds::THEMATIC_BREAK, $line)
            && $this->indents->startsItem($line, $before->kind, $before->lists);
    }

    /**
     * @param list<int> $open
     */
    private function item(string $line, array $open): MarkdownFencePosition
    {
        // A fence or a comment may open on the marker line itself, so the item's content is read without its marker.
        $content = $this->indents->afterMarker($line);
        $lists = [...$open, $this->indents->contentIndent($line)];

        // Because "- - <!--" opens an item inside an item, the comment or fence opens in the innermost one.
        if ($this->indents->startsANestedItem($content)) {
            return $this->item(str_repeat(' ', array_last($lists)).$content, $lists);
        }

        if (1 === preg_match(self::COMMENT_START, $content, $start)) {
            return $this->inComment($lists, MarkdownLineKind::ListItem, $start[1]);
        }

        $fence = $this->fences->fenceAfter($content, null);
        $kind = null !== $fence ? MarkdownLineKind::Code : MarkdownLineKind::ListItem;

        return new MarkdownFencePosition($lists, $fence, $this->indents->opensWithCode($line) ? MarkdownLineKind::CodeItem : $kind, opensItem: null !== $fence);
    }

    /**
     * @param list<int> $open
     */
    private function opening(string $line, MarkdownFencePosition $before, array $open): MarkdownFencePosition
    {
        $content = $this->indents->outdented($line, $this->indents->innermost($open));
        $fence = $this->fences->fenceAfter($content, null);

        if (null !== $fence) {
            return new MarkdownFencePosition($open, $fence, MarkdownLineKind::Code);
        }

        if (1 === preg_match(self::COMMENT_START, $content, $start)) {
            return $this->inComment($open, MarkdownLineKind::Blank, $start[1]);
        }

        $kind = new MarkdownTextLines($this->fences, $this->indents)->kindOf($line, $before->kind, $open);
        // A line that continues a paragraph is lazy in CommonMark, so its indentation closes no list item; a quote marker starts a quote instead.
        $continues = $before->kind->isText() && $kind->isText() && 0 === preg_match(MarkdownPage::QUOTE_MARKER, $content);

        return new MarkdownFencePosition($continues ? $before->lists : $open, null, $kind);
    }
}
