<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Only a decision item that moves the symbol's caller to an issue by number, because a decision that keeps the work here, names another class's symbol or says it ambiguously must leave the claim to the reviewer.
final readonly class SuccessorDecisions
{
    private const string FENCE_OPENER = '/^([`~])\1{2,}+/';
    private const string LIST_MARKER = '/^(?:\d{1,9}[.)]|[-*+])( *)/';
    private const int MOST_INDENT = 3;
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

        foreach ($this->itemsOf((string) $this->withoutFences($task)) as $item) {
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

    // Fenced examples are cut out up to their closing fence or the end of the task, because an example decides nothing and an unclosed fence must not let its text count. Indents are measured from the enclosing list item's content column, as Markdown does, so an example under a numbered or nested item is still a fence.
    private function withoutFences(string $task): string
    {
        $kept = [];
        $columns = [];
        $fence = null;

        foreach (explode("\n", $task) as $line) {
            $line = str_replace("\t", '    ', $line);
            $indent = strspn($line, ' ');
            $text = substr($line, $indent);

            if (null !== $fence) {
                $isBlank = '' === rtrim($text);

                if (!$isBlank && $fence['base'] > 0 && $indent < $fence['base']) {
                    $fence = null;
                } else {
                    if ($indent - $fence['base'] <= self::MOST_INDENT && 1 === preg_match('/^'.preg_quote($fence['character'], '/').'{'.$fence['run'].',}[ ]*$/', rtrim($text, " \r"))) {
                        $fence = null;
                    }

                    continue;
                }
            }

            if ('' !== trim($text)) {
                while ([] !== $columns && $columns[array_key_last($columns)] > $indent) {
                    array_pop($columns);
                }
            }

            $base = [] === $columns ? 0 : $columns[array_key_last($columns)];
            $content = $text;
            $opens = $indent - $base <= self::MOST_INDENT;

            if ($opens && 1 === preg_match(self::LIST_MARKER, $text, $marker) && ('' !== $marker[1] || '' === trim($text, '-*+0123456789.) '))) {
                $spaces = strlen($marker[1]);
                $base = $indent + strlen($marker[0]) - $spaces + ($spaces > 4 || 0 === $spaces ? 1 : $spaces);
                $columns[] = $base;
                $content = ltrim(substr($text, strlen($marker[0])));
                $opens = $spaces <= 4;
            }

            if ($opens && 1 === preg_match(self::FENCE_OPENER, $content, $opener)) {
                $fence = ['character' => $opener[1], 'run' => strlen($opener[0]), 'base' => $base];

                continue;
            }

            $kept[] = $line;
        }

        return implode("\n", $kept);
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
