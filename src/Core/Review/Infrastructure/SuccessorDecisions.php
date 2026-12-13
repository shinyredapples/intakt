<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Only a decision item that moves the symbol's caller to an issue by number, because a decision that keeps the work here, names another class's symbol or says it ambiguously must leave the claim to the reviewer.
final readonly class SuccessorDecisions
{
    private const string DECISIONS_HEADING = '/^#{1,6}[ \t]+(?:[^\n]*?[ \t])?decisions\b[^\n]*$/im';
    private const string HEADING = '/^#{1,6}[ \t]/m';
    private const string ITEM_START = '/^[ \t]*(?:\d+[.)]|[-*+])[ \t]+/m';
    private const string CALLER = '/\b(?:callers?|call\s+sites?|wiring|usages?)\b/i';
    private const string TRANSFER = '/\b(?:move[sd]?|moving|defer(?:s|red)?|postpone[sd]?|left|leaves?|goes|go|belongs?|comes?|split(?:s)?(?:\s+out)?)\b(?:\s+\S+){0,3}?\s+(?:to|into|in|until|for)\s+(?:issue\s+|part\s+)?#\d+(?!\w)/i';
    private const string RETAINED = '/\b(?:not|never|no\s+longer|keeps?|kept|retains?|retained|stays?|remains?|here|this\s+(?:change|issue|part|pull\s+request))\b|n\'t\b/i';
    private const string SENTENCE_END = '/(?<=[.!?;])\s+/';
    private const string QUALIFIED = '/(?<![\w$\\\\])[\w\\\\]+(?:::|->)\w+/';

    public function moveTheCallerOf(string $task, string $symbol): bool
    {
        return array_any($this->itemsOf($task), fn (string $item): bool => 1 !== preg_match(self::RETAINED, $item)
            && array_any($this->sentencesOf($item), fn (string $sentence): bool => $this->movesTheCallerIn($sentence, $symbol)));
    }

    // The caller and the symbol before the transfer in one sentence that names no other symbol, because "The caller of Cart::total belongs here. The caller of Invoice::total moves to #12." moves nothing of Cart::total.
    private function movesTheCallerIn(string $sentence, string $symbol): bool
    {
        if (1 !== preg_match(self::TRANSFER, $sentence, $transfer, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        $before = substr($sentence, 0, $transfer[0][1]);
        preg_match_all(self::QUALIFIED, $sentence, $named);

        return 1 === preg_match($this->namePattern($symbol), $before)
            && 1 === preg_match(self::CALLER, $before)
            && array_all($named[0], fn (string $other): bool => 1 === preg_match($this->namePattern($symbol), $other));
    }

    /**
     * @return list<string>
     */
    private function sentencesOf(string $item): array
    {
        $sentences = preg_split(self::SENTENCE_END, $item);

        return false === $sentences ? [] : $sentences;
    }

    // In the qualified form the claim names (Cart::total or Cart->total, with or without a namespace), and a bare name never as part of another class's, because Invoice::total moves nothing of Cart::total.
    private function namePattern(string $symbol): string
    {
        $parts = array_map(static fn (string $part): string => preg_quote($part, '/'), explode('::', $symbol));

        return '/(?<![\w$])(?<!::)(?<!->)'.implode('(?:::|->)', $parts).'(?!\w)(?!::|->)/';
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
}
