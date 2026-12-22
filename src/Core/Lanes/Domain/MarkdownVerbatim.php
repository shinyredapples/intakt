<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// A fenced block, or HTML whose content is no Markdown, because a "#" line in either is no heading.
final readonly class MarkdownVerbatim
{
    private const string FENCE = '/^ {0,3}(?:(`{3,})[^`]*|(~{3,}).*)$/s';
    private const array RAW = ['/^ {0,3}<!--/' => '/-->/', '#^ {0,3}<(?:pre|script|style|textarea)(?:[ >]|$)#i' => '#</(?:pre|script|style|textarea)>#i'];

    private function __construct(
        // Null for HTML, because only the opening line of a fenced block counts as what encloses its lines.
        public ?int $fenceLine,
        private string $end,
    ) {
    }

    public static function openedBy(string $line, int $at): ?self
    {
        if (1 === preg_match(self::FENCE, $line, $marker)) {
            return new self($at, '' === $marker[1] ? $marker[2] : $marker[1]);
        }

        $raw = array_find_key(self::RAW, static fn (string $end, string $start): bool => 1 === preg_match($start, $line));

        return null === $raw ? null : new self(null, self::RAW[$raw]);
    }

    // Also asked about HTML's own first line, because a comment may end where it starts.
    public function endsWith(string $line): bool
    {
        if (null === $this->fenceLine) {
            return 1 === preg_match($this->end, $line);
        }

        $text = ltrim($line, ' ');

        return strlen($line) - strlen($text) < 4 && strlen($text) >= strlen($this->end) && strspn($text, $this->end[0]) === strlen($text);
    }
}
