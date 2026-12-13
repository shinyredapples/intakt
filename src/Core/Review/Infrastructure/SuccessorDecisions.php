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
    private const string RETAINED = '/\b(?:not|never|no\s+longer|keeps?|kept|retains?|retained)\b|n\'t\b/i';

    public function moveTheCallerOf(string $task, string $symbol): bool
    {
        $named = $this->namePattern($symbol);

        return array_any($this->itemsOf($task), static fn (string $item): bool => 1 === preg_match($named, $item)
            && 1 === preg_match(self::CALLER, $item)
            && 1 === preg_match(self::TRANSFER, $item)
            && 1 !== preg_match(self::RETAINED, $item));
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
