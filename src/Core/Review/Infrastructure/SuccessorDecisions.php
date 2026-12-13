<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Only a decision item that moves the symbol's caller to an issue by number, because a decision that keeps the work here, names another class's symbol or says it ambiguously must leave the claim to the reviewer.
final readonly class SuccessorDecisions
{
    private const string DECISIONS_HEADING = '/^#{1,6}[ \t]+(?:[^\n]*?[ \t])?decisions\b[^\n]*$/im';
    private const string HEADING = '/^#{1,6}[ \t]/m';
    private const string ITEM_START = '/^[ \t]*(?:\d+[.)]|[-*+])[ \t]+/m';
    // One fixed form only, at the start of a sentence: the caller of the symbol is the subject and moves straight to an issue by number, and the sentence ends there, because a pattern that lets other words between the caller, the symbol and the transfer moves what the decision keeps ("The caller of Cart::total is required now, but rounding moves to #12."); any other wording leaves the claim to the reviewer.
    private const string MOVED_CALLER = '/^\s*(?:(?:the\s+)?(?:production\s+)?(?:callers?|call\s+sites?)\s+of\s+%1$s|wiring\s+%1$s(?:\s+into\s+[\w`]+)?|%1$s\'s\s+(?:production\s+)?(?:callers?|call\s+sites?|wiring))'
        .'\s+(?:moves?|(?:is|are)\s+(?:moved|deferred)|goes|go)\s+to\s+(?:issue\s+)?#\d+(?!\w)\s*(?:[.;]\s*)?$/i';
    private const string RETAINED = '/\b(?:not|never|no\s+longer|keeps?|kept|retains?|retained|stays?|remains?|here|this\s+(?:change|issue|part|pull\s+request))\b|n\'t\b/i';
    private const string SENTENCE_END = '/(?<=[.!?;])\s+/';

    public function moveTheCallerOf(string $task, string $symbol): bool
    {
        return array_any($this->itemsOf($task), fn (string $item): bool => 1 !== preg_match(self::RETAINED, $item)
            && array_any($this->sentencesOf($item), fn (string $sentence): bool => $this->movesTheCallerIn($sentence, $symbol)));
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

    private function movesTheCallerIn(string $sentence, string $symbol): bool
    {
        return 1 === preg_match(sprintf(self::MOVED_CALLER, $this->writtenFormOf($symbol)), trim($sentence));
    }

    // In the qualified form the claim names (Cart::total or Cart->total(), with or without a namespace, in backticks or not), and a bare name never, because Invoice::total or total() moves nothing of Cart::total.
    private function writtenFormOf(string $symbol): string
    {
        $parts = array_map(static fn (string $part): string => preg_quote($part, '/'), explode('::', $symbol));

        return '`?(?<![\w$])(?:[\w\\\\]*\\\\)?(?<!::)(?<!->)'.implode('(?:::|->)', $parts).'(?:\(\))?`?(?![\w:-])';
    }
}
