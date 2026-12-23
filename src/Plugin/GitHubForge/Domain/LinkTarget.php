<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// Where a link's address and title are written, read as one, because GitHub reads no code span that opens inside them (https://spec.commonmark.org/0.31.2/#inline-link).
final readonly class LinkTarget
{
    // A line break with the quote markers of the next line, because they are no part of the text.
    private const string LINE_BREAK = '\R[ \t]*+(?:>[ \t]*+)*+';
    private const string GAP = '(?:[ \t\x0B\f]|'.self::LINE_BREAK.')';
    private const string TITLE = '(?:"(?:\\\\.|[^"\\\\])*+"|\'(?:\\\\.|[^\'\\\\])*+\'|\((?:\\\\.|[^()\\\\])*+\))';
    private const string END_OF_A_LINK = self::GAP.'++'.self::TITLE.self::GAP.'*+\)|'.self::GAP.'*+\)';
    private const string END_OF_A_DEFINITION = '(?:'.self::GAP.'++'.self::TITLE.')?[ \t]*+(?:'.self::LINE_BREAK.'|\z)';
    private const string START_OF_A_DEFINITION = '\[(?![\^\s]*\])(?!\^)(?:\\\\.|[^\[\]\\\\]){1,999}+\]:'.self::GAP.'*+';
    private const string MARKERS = '[ \t>]*+(?:(?:[-*+]|\d{1,9}[.)])[ \t]++[ \t>]*+)*+';
    private const string ADDRESS_WITHOUT_BRACKETS = '(?:\\\\[!-/:-@\[-`{-\~]|[^\s()])*+';
    private const int DEEPEST_BRACKET = 32;

    public static function startingAt(int $offset, string $text): string
    {
        $opened = self::endOf('\('.self::GAP.'*+', $text, $offset);
        $address = null === $opened ? null : self::endOfAddress($text, $opened);
        $end = null === $address ? null : self::endOf(self::END_OF_A_LINK, $text, $address);

        return null === $end ? '' : substr($text, $offset, $end - $offset);
    }

    // The link definitions a paragraph starts with, with the markers before them, because the paragraph's text begins after them (https://spec.commonmark.org/0.31.2/#link-reference-definitions).
    public static function definitionsIn(string $text): string
    {
        $end = 0;
        $start = self::endOf(self::MARKERS.self::START_OF_A_DEFINITION, $text, 0);

        while (null !== $start && null !== $defined = self::endOfDefinition($text, $start)) {
            $end = $defined;
            $start = self::endOf(self::START_OF_A_DEFINITION, $text, $end);
        }

        return substr($text, 0, $end);
    }

    private static function endOf(string $pattern, string $text, int $offset): ?int
    {
        $matched = preg_match('~\G(?:'.$pattern.')~s', $text, $match, 0, $offset);

        if (false === $matched) {
            throw TextNotRead::because(preg_last_error_msg());
        }

        return 1 === $matched ? $offset + strlen($match[0] ?? '') : null;
    }

    private static function endOfAddress(string $text, int $offset): ?int
    {
        return '<' === substr($text, $offset, 1) ? self::endOf('<(?:\\\\.|[^<>\r\n\\\\])*+>', $text, $offset) : self::endOfBareAddress($text, $offset);
    }

    // Counted and not matched, because GitHub gives up at the 33rd bracket inside another, while a pattern would search the whole text at every link; an address a space ends may leave a bracket open there.
    private static function endOfBareAddress(string $text, int $offset): ?int
    {
        $depth = 0;
        $end = self::endOf(self::ADDRESS_WITHOUT_BRACKETS, $text, $offset) ?? $offset;

        while ('(' === ($bracket = substr($text, $end, 1)) || (')' === $bracket && 0 < $depth)) {
            $depth += '(' === $bracket ? 1 : -1;

            if (self::DEEPEST_BRACKET < $depth) {
                return null;
            }

            $end = self::endOf(self::ADDRESS_WITHOUT_BRACKETS, $text, $end + 1) ?? $end;
        }

        return $end;
    }

    private static function endOfDefinition(string $text, int $start): ?int
    {
        $address = self::endOfAddress($text, $start);

        return null === $address || $address === $start ? null : self::endOf(self::END_OF_A_DEFINITION, $text, $address);
    }
}
