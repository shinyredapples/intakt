<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Only a decision item that moves the symbol's caller to an issue by number, because a decision that keeps the work here, names another class's symbol or says it ambiguously must leave the claim to the reviewer.
final readonly class SuccessorDecisions
{
    // Up to its closing fence or the end of the task, because an example in a fence decides nothing and an unclosed fence must not let its text count. The closer follows Markdown (at most three spaces of indent, the opener's character at least as often as the opener, nothing but blanks after it), so a marker indented further stays inside the example and a longer closer ends it; the possessive run keeps the opener at its full length.
    private const string FENCE = '/^[ \t]*(([`~])\2{2,}+)[^\n]*\n.*?(?:^ {0,3}\1\2*+[ \t]*$|\z)/ms';
    private const string DECISIONS_HEADING = '/^#{1,6}[ \t]+(?:[^\n]*?[ \t])?decisions\b[^\n]*$/im';
    private const string HEADING = '/^#{1,6}[ \t]/m';
    private const string ITEM_START = '/^[ \t]*(?:\d+[.)]|[-*+])[ \t]+/m';
    // One fixed sentence only: the caller of the qualified symbol is the subject, goes straight to "moves to #N", "is deferred to #N" or "goes to #N" and ends there, because other words between the caller, the symbol and the transfer move what the decision keeps ("The caller of Cart::total is required now, but rounding moves to #12."); any other wording leaves the claim to the reviewer.
    private const string MOVED_CALLER = '/^(?:the\s+)?(?:production\s+)?caller\s+of\s+%1$s\s+(?:moves|is\s+deferred|goes)\s+to\s+#(\d+)\s*\.?$/i';
    private const string RETAINED = '/\b(?:not|never|no\s+longer|keeps?|kept|retains?|retained|stays?|remains?|here|this\s+(?:change|issue|part|pull\s+request))\b|n\'t\b/i';
    private const string SENTENCE_END = '/(?<=[.!?;])\s+/';

    // The issue numbers the decisions move the symbol's caller to, none when no decision does, because a changed number is a changed boundary that must end the exception.
    /**
     * @return list<int>
     */
    public function successorsOf(string $task, string $symbol): array
    {
        $successors = [];

        foreach ($this->itemsOf((string) preg_replace(self::FENCE, '', $task)) as $item) {
            if (1 === preg_match(self::RETAINED, $item)) {
                continue;
            }

            foreach ($this->sentencesOf($item) as $sentence) {
                if (1 === preg_match(sprintf(self::MOVED_CALLER, $this->writtenFormOf($symbol)), trim($sentence), $moved)) {
                    $successors[] = (int) $moved[1];
                }
            }
        }

        return array_values(array_unique($successors));
    }

    /**
     * @return list<string>
     */
    private function itemsOf(string $task): array
    {
        $items = [];

        foreach ($this->sectionsOf($task) as $section) {
            $split = preg_split(self::ITEM_START, $section);
            $items = [...$items, ...(false === $split ? [] : $split)];
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function sectionsOf(string $task): array
    {
        preg_match_all(self::DECISIONS_HEADING, $task, $headings, PREG_OFFSET_CAPTURE);

        return array_map(static function (array $heading) use ($task): string {
            $body = preg_split(self::HEADING, substr($task, $heading[1] + strlen($heading[0])), 2);

            return false === $body ? '' : $body[0];
        }, $headings[0]);
    }

    /**
     * @return list<string>
     */
    private function sentencesOf(string $item): array
    {
        $sentences = preg_split(self::SENTENCE_END, $item);

        return false === $sentences ? [] : $sentences;
    }

    // In the qualified form the claim names (Cart::total or Cart->total(), in backticks or not), and a bare name never, because Invoice::total or total() moves nothing of Cart::total. A namespace only the claim's own, so a decision for Sales\Cart never covers Billing\Cart or a claim that names none.
    private function writtenFormOf(string $symbol): string
    {
        $namespace = str_contains($symbol, '\\') ? (string) preg_replace('/\\\\[^\\\\]*$/', '', $symbol) : null;
        $member = (string) preg_replace('/^.*\\\\/', '', $symbol);
        $parts = array_map(static fn (string $part): string => preg_quote($part, '/'), explode('::', $member));
        $prefix = null === $namespace ? '' : '(?:\\\\?'.preg_quote($namespace.'\\', '/').')?';

        return '`?(?<![\w$\\\\])'.$prefix.'(?<!::)(?<!->)'.implode('(?:::|->)', $parts).'(?:\(\))?`?(?![\w:\\\\-])';
    }
}
