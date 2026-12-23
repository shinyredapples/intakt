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
        .'|(?<address>(?<![A-Za-z0-9.-])(?:(?:https?|ftp)://|www\.|github\.com/)(?:(?!\\\\*+`)[^\s<])++)'
        .'|(?<shorthand>(?<![A-Za-z0-9./@-])'.self::REPOSITORY.'(?:\#\d+|@[0-9a-f]{7,40})(?![A-Za-z0-9]))'
        .'|(?<bracket>!?\[|\])~is';

    // Without the code spans, because GitHub links nothing in them, but with each backtick run that pairs with no other.
    /**
     * @return list<InlinePart>
     */
    public static function partsOf(string $text): array
    {
        $parts = [];
        $offset = 0;

        foreach (LinkTarget::definitionsIn($text) as $piece) {
            array_push($parts, ...self::partsReadApart($piece, $offset));
            $offset += strlen($piece);
        }

        return [...$parts, ...self::partsFrom($offset, $text)];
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
            $isText = in_array($part->kind, [InlinePartKind::Escape, InlinePartKind::Backticks, InlinePartKind::Bracket], true);
            $offset = $isText ? $part->start + 1 : $part->end();

            if (!$isText) {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    // Apart from the text around it, because a backtick in there pairs with none outside.
    /**
     * @return list<InlinePart>
     */
    private static function partsReadApart(string $apart, int $start): array
    {
        return array_map(static fn (InlinePart $part): InlinePart => new InlinePart(
            InlinePartKind::Comment === $part->kind ? InlinePartKind::CommentInTarget : $part->kind,
            $part->text,
            $start + $part->start,
        ), self::partsFrom(0, $apart));
    }

    /**
     * @return list<InlinePart>
     */
    private static function partsFrom(int $offset, string $text): array
    {
        $parts = [];
        $runs = BacktickRuns::in($text);
        $brackets = new OpenBrackets();

        while (($part = self::firstPart($text, $offset)) instanceof InlinePart) {
            $endOfSpan = $runs->endOfSpan($part);

            if (null !== $endOfSpan) {
                $offset = $endOfSpan;

                continue;
            }

            $parts[] = $part;
            $offset = $part->end();
            $apart = self::textReadApartAfter($part, $brackets, $text);

            // Read on here and not in a call of its own, because each address in such a rest has one too, and thousands of nested calls would use up the memory.
            if (InlinePartKind::Address === $part->kind && $offset + strlen($apart) === strlen($text)) {
                [$runs, $brackets] = [$runs->readApart(), new OpenBrackets()];

                continue;
            }

            array_push($parts, ...self::partsReadApartAfter($part, $apart));
            $offset += strlen($apart);
        }

        return $parts;
    }

    private static function textReadApartAfter(InlinePart $part, OpenBrackets $brackets, string $text): string
    {
        return match ($part->kind) {
            InlinePartKind::Bracket => $brackets->targetAfter($part, $text),
            InlinePartKind::Address => $brackets->areOpen() ? '' : self::restOfAddress($text, $part->end()),
            default => '',
        };
    }

    // From a backtick on, because GitHub takes it into most addresses that stand outside brackets and reads it as Markdown behind others; read apart, it opens no code span in either case.
    private static function restOfAddress(string $text, int $offset): string
    {
        $matched = preg_match('/\G[^\s<`]*+`[^\s<]*+/', $text, $rest, 0, $offset);

        return false === $matched ? throw TextNotRead::because(preg_last_error_msg()) : ($rest[0] ?? '');
    }

    /**
     * @return list<InlinePart>
     */
    private static function partsReadApartAfter(InlinePart $part, string $apart): array
    {
        // With the "]" before a target, because an address right after "](" ends at the link's ")".
        $before = InlinePartKind::Bracket === $part->kind ? $part->text : '';

        return '' === $apart ? [] : self::partsReadApart($before.$apart, $part->end() - strlen($before));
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
        $keptInside = '](' === substr($text, max(0, $start - 2), 2) ? '' : ')';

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
