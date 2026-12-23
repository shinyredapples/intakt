<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Where a line of Markdown stands, read line by line as CommonMark and GitHub's tables do, because a backtick pairs only inside its own block. In doubt a line counts as prose, because a needless pair of backticks only shows and a missed reference links.
#[Exclude]
final readonly class MarkdownPlace
{
    private const string FENCE = '/^ {0,3}(`{3,}(?=[^`]*$)|~{3,})/';
    private const string HEADING_OR_BREAK = '/^(?: {0,3}#{1,6}(?: |$)|'.ContainedLine::BREAK.')/';
    private const string SETEXT_UNDERLINE = '/^ {0,3}(?:=+|-+) *$/';
    private const int INDENTED_CODE = 4;

    private function __construct(
        public MarkdownLine $kind,
        private ContainedLine $line,
        private string $fence = '',
        private ?HtmlBlock $html = null,
        public int $linesBefore = 0,
    ) {
    }

    public static function atTheStart(): self
    {
        return new self(MarkdownLine::Blank, ContainedLine::atTheStart());
    }

    public function after(string $line, string $next): self
    {
        $following = $this->line->followedBy(rtrim($line, "\r\n"));

        if (!$following->isInTheContainersOf($this->line)) {
            $afterTheEnd = new self(MarkdownLine::Blank, $following);

            return $afterTheEnd->isLazyTextAfter($this) ? $this->tableRow($this->line->withTextOf($following), $next) ?? $this->continued() : $afterTheEnd->read($following, $next);
        }

        if ('' !== $this->fence || true === $this->html?->isOpen) {
            return $this->inTheOpenBlock($following->text);
        }

        if (MarkdownLine::Paragraph === $this->kind && 1 === preg_match(self::SETEXT_UNDERLINE, $following->text)) {
            return clone($this->continued(), ['kind' => MarkdownLine::Alone]);
        }

        return $this->read($following, $next);
    }

    // Text after a paragraph in a quote or an item continues it, because the marker or the indent may be left out (https://spec.commonmark.org/0.31.2/#lazy-continuation-line).
    private function isLazyTextAfter(self $before): bool
    {
        return MarkdownLine::Paragraph === $before->kind
            && !$this->line->isBlank()
            && !$this->line->opened($this->kind) instanceof ContainedLine
            && !$this->ownBlock($this->line) instanceof self;
    }

    private function ownBlock(ContainedLine $line): ?self
    {
        if (1 === preg_match(self::FENCE, $line->text, $fence)) {
            return new self(MarkdownLine::Code, $line, $fence[1]);
        }

        $html = HtmlBlock::openedBy($line->text, $this->kind);

        if ($html instanceof HtmlBlock) {
            return new self(MarkdownLine::Html, $line, '', $html);
        }

        return 1 === preg_match(self::HEADING_OR_BREAK, $line->text) ? new self(MarkdownLine::Alone, $line) : null;
    }

    // Rows without a "|" too, because GitHub ends a table only at a blank line or another block.
    private function tableRow(ContainedLine $line, string $next): ?self
    {
        $below = $line->followedBy(rtrim($next, "\r\n"));
        $isHeader = $below->isInTheContainersOf($line) && TableRow::isHeader($line->text, $below->text);

        return MarkdownLine::Row === $this->kind || $isHeader ? new self(MarkdownLine::Row, $line) : null;
    }

    private function continued(): self
    {
        return clone($this, ['linesBefore' => $this->linesBefore + 1]);
    }

    private function inTheOpenBlock(string $text): self
    {
        if ('' === $this->fence) {
            return clone($this->continued(), ['html' => $this->html?->after($text)]);
        }

        // A longer run of the same character closes the fence too (https://spec.commonmark.org/0.31.2/#fenced-code-blocks).
        $closing = '/^ {0,3}'.$this->fence.$this->fence[0].'* *$/';

        return clone($this->continued(), ['fence' => 1 === preg_match($closing, $text) ? '' : $this->fence]);
    }

    private function read(ContainedLine $line, string $next): self
    {
        $inside = $line->opened($this->kind);

        if ($inside instanceof ContainedLine) {
            return new self(MarkdownLine::Blank, $inside)->read($inside, $next);
        }

        if ($line->isBlank()) {
            return new self(MarkdownLine::Blank, $line);
        }

        return $this->ownBlock($line) ?? $this->tableRow($line, $next) ?? $this->prose($line);
    }

    private function prose(ContainedLine $line): self
    {
        if (MarkdownLine::Paragraph === $this->kind) {
            return $this->continued();
        }

        return new self(strspn($line->text, ' ') < self::INDENTED_CODE ? MarkdownLine::Paragraph : MarkdownLine::Alone, $line);
    }
}
