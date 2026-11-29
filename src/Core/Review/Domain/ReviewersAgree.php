<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Plain code decides whether the Code reviewers' verdict step needs a model call, because agreeing reviewers leave the model nothing to sort (docs/design/05-architecture/07-reviews.md); a rule, not a service.
#[Exclude]
final readonly class ReviewersAgree
{
    // A backslash escape first because an escaped backtick opens no span while the backtick after an escaped backslash does (CommonMark), a whole backtick run because a span never opens inside one, Unicode mode because a nonbreaking space is prose white space too.
    private const string BACKSLASH_ESCAPE_OR_BACKTICK_RUN_OR_WHITE_SPACE = '/\\\\[\\\\`]|`+|\s+/u';

    // The CommonMark line endings only (LF, CR, CRLF), because a CRLF finding would otherwise let a span cross the paragraph again, and \R would also read the byte 0x85 that ends letters like Cyrillic "х" as a line ending and split inside the letter. Atomic groups because a CRLF is one line ending: with backtracking its CR and LF would match as two and split a span that holds a single line break.
    private const string BLANK_LINE = '/(?>\r\n|\r|\n)[ \t]*(?>\r\n|\r|\n)/u';

    // A line ending before a line that starts a CommonMark block (up to three spaces, then a bullet or ordered list marker followed by a space or the line end, a heading, a block quote or a fence), because a code span never crosses into another block; the lookahead reads a few bytes of one line, so the split stays linear.
    private const string BLOCK_START = '/(?>\r\n|\r|\n)(?= {0,3}(?:(?:[-*+]|[0-9]+[.)])(?:[ \t\r\n]|\z)|#|>|`{3,}|~{3,}))/u';

    /**
     * @param list<Verdict> $verdicts
     */
    public function agree(array $verdicts, string $change): bool
    {
        // One verdict agrees with itself, because a panel where one reviewer answered leaves the model nothing to reconcile.
        if ([] === $verdicts || array_any($verdicts, $this->needsTheModel(...))) {
            return false;
        }

        return $this->everyDecisionIsTheSame($verdicts)
            && $this->everyFindingIsShared($verdicts)
            && $this->everyFindingPassesTheQuoteCheck($verdicts, $change);
    }

    // Sent to the model because a P3 or a follow-up may be deferred and only the model marks defer or reject, and because a failed review gave no verdict to agree with.
    private function needsTheModel(Verdict $verdict): bool
    {
        return [] !== $verdict->follow_ups
            || $verdict->isFailedReview()
            || $verdict->withholdsApprovalWithoutFinding()
            || array_any($verdict->findings, static fn (Finding $finding): bool => Severity::P3 === $finding->severity);
    }

    /**
     * @param non-empty-list<Verdict> $verdicts
     */
    private function everyDecisionIsTheSame(array $verdicts): bool
    {
        return array_all($verdicts, static fn (Verdict $verdict): bool => $verdict->verdict === $verdicts[0]->verdict);
    }

    /**
     * @param non-empty-list<Verdict> $verdicts
     */
    private function everyFindingIsShared(array $verdicts): bool
    {
        $keys = array_map($this->keysOf(...), $verdicts);

        return array_all($keys, static fn (array $theirs): bool => $theirs === $keys[0]);
    }

    /**
     * @param non-empty-list<Verdict> $verdicts
     */
    private function everyFindingPassesTheQuoteCheck(array $verdicts, string $change): bool
    {
        $quotes = new QuotesInChange();

        return array_all($verdicts, static fn (Verdict $verdict): bool => array_all(
            $verdict->findings,
            static fn (Finding $finding): bool => null === $quotes->reasonToDrop($finding, $change),
        ));
    }

    /**
     * @return list<string>
     */
    private function keysOf(Verdict $verdict): array
    {
        // Serialized, so a finding's text cannot forge the boundaries; the file counts because the same wording elsewhere is another finding, the line does not because reviewers point at neighboring lines of one defect.
        $keys = [];
        foreach ($verdict->findings as $finding) {
            $keys[] = serialize([$finding->severity->value, $finding->file, ...$this->words($finding->text)]);
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    /**
     * @return array{bool, string}
     */
    private function words(string $text): array
    {
        // Never lower-cased, because case counts in code; text that is not valid UTF-8 is compared exactly, so two different broken texts never collapse into one.
        if (!mb_check_encoding($text, 'UTF-8')) {
            return [true, $text];
        }

        $words = [];
        foreach ($this->blocks($text) as $block) {
            $blockWords = $this->paragraphWords($block);
            // Exact, byte for byte, when a backtick run finds no closer in its block: it may have paired with a span opener that only a full Markdown parser would find, and an exact text never agrees with a different one. The flag keeps an exact text apart from collapsed words that read the same.
            if (null === $blockWords) {
                return [true, $text];
            }
            if ('' !== $blockWords) {
                $words[] = $blockWords;
            }
        }

        return [false, implode(' ', $words)];
    }

    /**
     * @return list<string>
     */
    private function blocks(string $text): array
    {
        // Split at blank lines and before every line that starts a block, because a code span never crosses either (CommonMark), so a lone backtick cannot pair with a span opener of a later paragraph or list item.
        $blocks = [];
        foreach ($this->split(self::BLANK_LINE, $text) as $paragraph) {
            array_push($blocks, ...$this->split(self::BLOCK_START, $paragraph));
        }

        return $blocks;
    }

    /**
     * @return list<string>
     */
    private function split(string $pattern, string $text): array
    {
        $parts = preg_split($pattern, $text);

        return false === $parts ? [$text] : $parts;
    }

    private function paragraphWords(string $text): ?string
    {
        $runs = new BacktickRuns($text);
        $words = '';
        $cursor = 0;
        while (1 === preg_match(self::BACKSLASH_ESCAPE_OR_BACKTICK_RUN_OR_WHITE_SPACE, $text, $match, PREG_OFFSET_CAPTURE, $cursor)) {
            [$token, $offset] = $match[0];
            $end = $offset + strlen($token);
            // Spans are kept byte for byte because "A B" and "A  B" name different literals.
            if ('`' === $token[0]) {
                $closed = $runs->spanEnd(strlen($token), $end);
                if ($closed === $end) {
                    return null;
                }
                $end = $closed;
            }
            $words .= substr($text, $cursor, $offset - $cursor).(str_contains('\\`', $token[0]) ? substr($text, $offset, $end - $offset) : ' ');
            $cursor = $end;
        }

        // Only the space that collapsed white space leaves, because PHP's default list also drops a NUL, which is text and not white space.
        return trim($words.substr($text, $cursor), ' ');
    }
}
