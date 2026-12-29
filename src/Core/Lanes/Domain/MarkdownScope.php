<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The page itself, a list item or a block quote, each with headings, a table and a fence of its own, because a heading in a quote encloses nothing after the quote.
#[Exclude]
final class MarkdownScope
{
    private const string QUOTE = '/^ {0,3}> ?/';
    private const string ITEM = '/^( {0,3})([-+*]|(\d{1,9})[.)])( +|$)/';
    private const string HEADING = '/^ {0,3}(#{1,6})(?: |$)/';
    private const string UNDERLINE = '/^ {0,3}(?:=+|-+)$/';
    private const string RULE = '/^ {0,3}(?:(?:\* *){3,}|(?:- *){3,}|(?:_ *){3,})$/';
    private const string DELIMITER_ROW = '/^(?=.*\|)(?=.*-)[ |:-]+$/';

    // Of the line read last: false for code and raw HTML, because brackets there are no link.
    public private(set) bool $holdsLinks = false;

    /** @var array<int, list<int>> */
    private array $headings = [];

    /** @var list<int> */
    private array $paragraph = [];
    private int $openSpan = 0;
    private ?int $tableHeader = null;
    private ?MarkdownVerbatim $verbatim = null;

    private function __construct(
        private readonly ?int $openedAt = null,
        // Null for a quote, because its lines carry their own marker.
        private readonly ?int $indent = null,
        // The dash, star or plus of a bullet, the dot or parenthesis behind a number, because another sign starts another list.
        private readonly ?string $sign = null,
    ) {
    }

    public static function page(): self
    {
        return new self();
    }

    // With what the line holds behind the marker, because a quote or an item can open another on the same line; null when it opens neither.
    /**
     * @return array{self, string}|null
     */
    public static function openedBy(string $line, int $at): ?array
    {
        if (1 === preg_match(self::QUOTE, $line, $marker)) {
            return [new self($at), substr($line, strlen($marker[0]))];
        }

        if (self::isRule($line) || 1 !== preg_match(self::ITEM, $line, $marker)) {
            return null;
        }

        $text = substr($line, strlen($marker[0]));
        // Five spaces or more start indented code in the item, so only the first belongs to the marker.
        $spaces = '' === $text || strlen($marker[4]) > 4 ? 1 : strlen($marker[4]);
        $indent = strlen($marker[1].$marker[2]) + $spaces;

        return [new self($at, $indent, substr($marker[2], -1)), substr($line, $indent)];
    }

    // An item that does not start at 1, because only a list that does interrupts a paragraph.
    public static function startsPastOne(string $line): bool
    {
        return 1 === preg_match(self::ITEM, $line, $marker) && '' !== $marker[3] && 1 !== (int) $marker[3];
    }

    public function isQuote(): bool
    {
        return null !== $this->openedAt && null === $this->indent;
    }

    public function isItemOfTheSameListAs(string $line): bool
    {
        return 1 === preg_match(self::ITEM, $line, $marker) && substr($marker[2], -1) === $this->sign;
    }

    public function holdsAnOpenParagraph(): bool
    {
        return [] !== $this->paragraph;
    }

    // Null when the line lies outside this scope, because the scope then ends there.
    public function within(string $line): ?string
    {
        if (null === $this->indent) {
            return 1 === preg_match(self::QUOTE, $line, $marker) ? substr($line, strlen($marker[0])) : null;
        }

        return '' === $line || strspn($line, ' ') >= $this->indent ? substr($line, $this->indent) : null;
    }

    public function isVerbatim(): bool
    {
        return $this->verbatim instanceof MarkdownVerbatim;
    }

    // Without the paragraph's own markers too, because Markdown lets text right under a paragraph go on with it.
    public function goesOnWith(string $line): bool
    {
        return [] !== $this->paragraph && '' !== $line && !self::startsABlock($line);
    }

    // Only a list that starts at 1 and has text interrupts a paragraph, so a line that begins with a year is no list.
    public function letsOpen(string $line): bool
    {
        if ([] === $this->paragraph || 1 !== preg_match(self::ITEM, $line, $marker)) {
            return true;
        }

        return strlen($line) > strlen($marker[0]) && !self::startsPastOne($line) && !self::isDelimiterRow($line);
    }

    public function endParagraph(): void
    {
        $this->paragraph = [];
        $this->openSpan = 0;
        $this->tableHeader = null;
    }

    public function read(string $line, int $at): void
    {
        $this->holdsLinks = true;
        if ($this->verbatim instanceof MarkdownVerbatim) {
            $this->holdsLinks = false;
            $this->verbatim = $this->verbatim->endsWith($line) ? null : $this->verbatim;
        } elseif ('' === $line) {
            $this->endParagraph();
        } elseif (str_starts_with($line, '    ')) {
            $this->readIndented($line, $at);
        } elseif (!$this->readBlockStart($line, $at) && null === $this->tableHeader) {
            $this->goOn($line, $at);
        }
    }

    // A heading above the asked line is named once and then forgotten, because an underlined one can hold every line above it and a page asks again for each moved line.
    /**
     * @return list<int>
     */
    public function linesAbove(int $at): array
    {
        $headings = array_filter($this->headings, static fn (array $lines): bool => $lines !== [$at]);
        $this->headings = array_diff_key($this->headings, $headings);

        return array_values(array_filter([$this->openedAt, ...array_merge(...$headings), $this->tableHeader, $this->verbatim?->fenceLine], static fn (?int $line): bool => null !== $line && $line !== $at));
    }

    private static function isRule(string $line): bool
    {
        return 1 === preg_match(self::RULE, $line);
    }

    private static function startsABlock(string $line): bool
    {
        return MarkdownVerbatim::openedBy($line, 0) instanceof MarkdownVerbatim || array_any([self::QUOTE, self::ITEM, self::HEADING, self::RULE], static fn (string $start): bool => 1 === preg_match($start, $line));
    }

    private static function isDelimiterRow(string $line): bool
    {
        return 1 === preg_match(self::DELIMITER_ROW, $line);
    }

    // Only an open paragraph, because a line indented this far is code otherwise.
    private function readIndented(string $line, int $at): void
    {
        if ([] === $this->paragraph) {
            $this->holdsLinks = false;

            return;
        }

        $this->goOn($line, $at);
    }

    private function readBlockStart(string $line, int $at): bool
    {
        if (1 === preg_match(self::HEADING, $line, $marker)) {
            $this->enter(strlen($marker[1]), [$at]);

            return true;
        }

        if ([] !== $this->paragraph && 1 === preg_match(self::UNDERLINE, $line)) {
            $this->enter(str_contains($line, '=') ? 1 : 2, $this->paragraph);

            return true;
        }

        if ([] !== $this->paragraph && self::isDelimiterRow($line)) {
            $header = array_last($this->paragraph);
            $this->endParagraph();
            $this->tableHeader = $header;

            return true;
        }

        return $this->readOpening($line, $at);
    }

    /**
     * @param list<int> $lines
     */
    private function enter(int $level, array $lines): void
    {
        $this->endParagraph();
        $this->headings = array_filter($this->headings, static fn (int $above): bool => $above < $level, ARRAY_FILTER_USE_KEY);
        $this->headings[$level] = $lines;
    }

    private function readOpening(string $line, int $at): bool
    {
        $verbatim = MarkdownVerbatim::openedBy($line, $at) ?? ([] === $this->paragraph ? MarkdownVerbatim::openedByLoneTag($line) : null);
        if (!$verbatim instanceof MarkdownVerbatim && !self::isRule($line)) {
            return false;
        }

        $this->endParagraph();
        $this->holdsLinks = false;
        $this->verbatim = null === $verbatim?->fenceLine && true === $verbatim?->endsWith($line) ? null : $verbatim;

        return true;
    }

    // A line on which a code span starts or ends counts as code whole, because a size may come out too large but never too small.
    private function goOn(string $line, int $at): void
    {
        $this->paragraph[] = $at;
        $openAbove = $this->openSpan;
        $this->openSpan = MarkdownCodeSpan::openAfter($line, $openAbove);
        $this->holdsLinks = 0 === $openAbove && 0 === $this->openSpan;
    }
}
