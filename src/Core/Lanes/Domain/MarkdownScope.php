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
    private const string FENCE = '/^ {0,3}(?:(`{3,})[^`]*|(~{3,}).*)$/s';
    // What HTML holds is no Markdown, so a "#" line in a comment or a <pre> is no heading.
    private const array RAW = ['/^ {0,3}<!--/' => '/-->/', '#^ {0,3}<(?:pre|script|style|textarea)(?:[ >]|$)#i' => '#</(?:pre|script|style|textarea)>#i'];

    /** @var array<int, list<int>> */
    private array $headings = [];

    /** @var list<int> */
    private array $paragraph = [];
    private ?int $tableHeader = null;
    private ?int $fenceLine = null;
    private string $fence = '';
    private ?string $rawEnd = null;

    private function __construct(
        private readonly ?int $openedAt = null,
        // Null for a quote, whose lines carry their own marker.
        private readonly ?int $indent = null,
    ) {
    }

    public static function page(): self
    {
        return new self();
    }

    // With what the line holds behind the marker; null when it opens neither a quote nor a list item.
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

        return [new self($at, $indent), (string) substr($line, $indent)];
    }

    // What the line holds inside this scope; null when the line lies outside it.
    public function within(string $line): ?string
    {
        if (null === $this->indent) {
            return 1 === preg_match(self::QUOTE, $line, $marker) ? substr($line, strlen($marker[0])) : null;
        }

        return '' === $line || strspn($line, ' ') >= $this->indent ? (string) substr($line, $this->indent) : null;
    }

    public function isVerbatim(): bool
    {
        return null !== $this->fenceLine || null !== $this->rawEnd;
    }

    // Text right under a paragraph belongs to it also without the paragraph's own markers.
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

        return strlen($line) > strlen($marker[0]) && ('' === $marker[3] || 1 === (int) $marker[3]) && !self::isDelimiterRow($line);
    }

    public function endParagraph(): void
    {
        $this->paragraph = [];
        $this->tableHeader = null;
    }

    public function read(string $line, int $at): void
    {
        if ($this->isVerbatim()) {
            $this->readVerbatim($line);
        } elseif ('' === $line) {
            $this->endParagraph();
        } elseif (str_starts_with($line, '    ')) {
            $this->paragraph = [] === $this->paragraph ? [] : [...$this->paragraph, $at];
        } elseif (!$this->readBlockStart($line, $at) && null === $this->tableHeader) {
            $this->paragraph[] = $at;
        }
    }

    /**
     * @return list<int>
     */
    public function lines(): array
    {
        return array_values(array_filter([$this->openedAt, ...array_merge(...$this->headings), $this->tableHeader, $this->fenceLine], is_int(...)));
    }

    private static function isRule(string $line): bool
    {
        return 1 === preg_match(self::RULE, $line);
    }

    private static function startsABlock(string $line): bool
    {
        return array_any([self::QUOTE, self::ITEM, self::HEADING, self::RULE, self::FENCE, ...array_keys(self::RAW)], static fn (string $start): bool => 1 === preg_match($start, $line));
    }

    private static function isDelimiterRow(string $line): bool
    {
        return 1 === preg_match(self::DELIMITER_ROW, $line);
    }

    private function readVerbatim(string $line): void
    {
        if (null !== $this->rawEnd) {
            $this->rawEnd = 1 === preg_match($this->rawEnd, $line) ? null : $this->rawEnd;

            return;
        }

        $text = ltrim($line, ' ');
        if (strlen($line) - strlen($text) < 4 && strlen($text) >= strlen($this->fence) && strspn($text, $this->fence[0]) === strlen($text)) {
            $this->fenceLine = null;
        }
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
        if (1 === preg_match(self::FENCE, $line, $marker)) {
            $this->endParagraph();
            $this->fenceLine = $at;
            $this->fence = '' === $marker[1] ? $marker[2] : $marker[1];

            return true;
        }

        $raw = array_find_key(self::RAW, static fn (string $end, string $start): bool => 1 === preg_match($start, $line));
        if (null !== $raw) {
            $this->endParagraph();
            $this->rawEnd = 1 === preg_match(self::RAW[$raw], $line) ? null : self::RAW[$raw];

            return true;
        }

        if (self::isRule($line)) {
            $this->endParagraph();

            return true;
        }

        return false;
    }
}
