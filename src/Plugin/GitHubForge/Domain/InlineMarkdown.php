<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

// The parts of a block's text in the order GitHub reads them, because whichever of an escape, a code span, a comment, a tag and an address opens first makes the others' markers literal.
final readonly class InlineMarkdown
{
    public const string TAG = '(?:<[A-Za-z][A-Za-z0-9-]*(?:\s+[A-Za-z_:][A-Za-z0-9_.:-]*(?:\s*=\s*(?:[^\s"\'=<>`]+|\'[^\']*\'|"[^"]*"))?)*\s*\/?>|<\/[A-Za-z][A-Za-z0-9-]*\s*>)';
    public const string REPOSITORY = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})/[A-Za-z0-9._-]+';
    private const string PART = '~(?<escape>\\\\[!-/:-@\[-`{-\~])'
        .'|(?<backticks>`+)'
        // "<!-->" and "<!--->" are whole comments (https://spec.commonmark.org/0.31.2/#html-comment).
        .'|(?<comment><!--(?:-?>|.*?-->))'
        .'|(?<autolink><[A-Za-z][A-Za-z0-9.+-]{1,31}:[^<>\x00-\x20]*>)'
        .'|(?<tag>'.self::TAG.'|<[A-Za-z0-9.!#$%&\'*+/=?^_`{|}\~-]+@[A-Za-z0-9.-]+>|<\?.*?\?>|<![A-Za-z][^>]*>|<!\[CDATA\[.*?\]\]>)'
        .'|(?<address>(?<![A-Za-z0-9.-])(?:https?://|www\.|github\.com/)[^\s<`]++)'
        .'|(?<shorthand>(?<![A-Za-z0-9./@-])'.self::REPOSITORY.'(?:\#\d+|@[0-9a-f]{7,40})(?![A-Za-z0-9]))~is';

    // Without the code spans, because GitHub links nothing in them, but with each backtick run that pairs with no other.
    /**
     * @return list<InlinePart>
     */
    public static function partsOf(string $text): array
    {
        $parts = [];
        $offset = 0;
        $runs = BacktickRuns::in($text);

        while (($part = self::firstPart($text, $offset)) instanceof InlinePart) {
            $endOfSpan = InlinePartKind::Backticks === $part->kind ? $runs->endOfSpan($part) : null;
            $offset = $endOfSpan ?? $part->end();
            $parts = null === $endOfSpan ? [...$parts, $part] : $parts;
        }

        return $parts;
    }

    // Without escapes and backticks, because GitHub reads no Markdown inside an HTML block.
    /**
     * @return list<InlinePart>
     */
    public static function partsOfHtml(string $html): array
    {
        $parts = [];
        $offset = 0;

        while (($part = self::firstPart($html, $offset)) instanceof InlinePart) {
            $isText = in_array($part->kind, [InlinePartKind::Escape, InlinePartKind::Backticks], true);
            $offset = $isText ? $part->start + 1 : $part->end();
            $parts = $isText ? $parts : [...$parts, $part];
        }

        return $parts;
    }

    private static function firstPart(string $text, int $offset): ?InlinePart
    {
        $matched = preg_match(self::PART, $text, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset);

        if (false === $matched) {
            throw TextNotRead::because(preg_last_error_msg());
        }

        $kind = array_find(InlinePartKind::cases(), static fn (InlinePartKind $kind): bool => null !== ($match[$kind->value][0] ?? null));

        if (!$kind instanceof InlinePartKind) {
            return null;
        }

        [$written, $start] = [$match[0][0] ?? '', $match[0][1] ?? $offset];
        $keptInside = str_ends_with(substr($text, 0, $start), '](') ? '' : ')';

        return new InlinePart($kind, InlinePartKind::Address === $kind ? self::untilAnUnopenedBracket($written, $keptInside) : $written, $start);
    }

    // An address ends before a bracket it did not open, so the text after a link is read too; outside a link's destination a ")" with more of the address behind it belongs to the address, as on GitHub.
    private static function untilAnUnopenedBracket(string $address, string $keptInside): string
    {
        $openers = [')' => '(', ']' => '['];
        $open = ['(' => 0, '[' => 0];

        for ($at = strcspn($address, '()[]'); $at < strlen($address); $at += 1 + strcspn($address, '()[]', $at + 1)) {
            $bracket = $address[$at];
            $opener = $openers[$bracket] ?? null;
            $isKept = $bracket === $keptInside && 0 < strcspn($address, '()[]', $at + 1);

            if (null !== $opener && 0 === $open[$opener] && !$isKept) {
                return substr($address, 0, $at);
            }

            $open[$opener ?? $bracket] = max(0, $open[$opener ?? $bracket] + (null === $opener ? 1 : -1));
        }

        return $address;
    }
}
