<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;

// By rule, file and symbol only, never by line or wording, because a reviewer raises the same missing caller again at a moved line, in other words and under a new id.
final readonly class MissingCallerClaims
{
    private const string RULE = '/\bno\s+overengineering\b/i';
    // Wording that says the symbol itself has no caller, with the symbol as the subject or object of that absence, because "Cart::total calls an adapter", "an unused parameter" or "Cart::total creates a formatter that is never used" under the same rule is another claim that keeps its severity. %1$s is the symbol in any of its written forms; at most three words between it and the absence, none of them one that starts another clause.
    private const string ABSENT_CALLER = '/\b(?:no|nothing|nobody)\b(?:\s+[^\s;]*[^\s.;]){0,3}?\s+(?:calls|uses|invokes|reaches)\s+(?:the\s+)?%1$s'
        .'|\bno\s+(?:production\s+)?(?:callers?|call\s+sites?|usages?)\s+(?:of|for)\s+(?:the\s+)?%1$s'
        .'|%1$s%2$s\s+(?:has|have)\s+(?:no|not\s+(?:a|any))\s+(?:production\s+)?(?:callers?|call\s+sites?|usages?)\b'
        .'|%1$s%2$s\s+(?:lacks?|is\s+(?:missing|without))\s+(?:an?\s+|any\s+)?(?:production\s+)?(?:callers?|call\s+sites?)\b'
        .'|%1$s%2$s\s+(?:is|are|stays?|remains?)\s+(?:still\s+)?(?:(?:never|not)\s+(?:yet\s+)?(?:called|used|invoked|wired)|unused)\b/i';
    private const string GAP = '(?:\s+(?!(?:that|which|who|whose|but|and|or|while|so|because|creates?|returns?|builds?|makes?)\b)[^\s;]*[^\s.;]){0,3}?';
    private const string OTHER_SUBJECT = '/\b(?:parameters?|arguments?|variables?|propert(?:y|ies)|imports?|options?)\b/i';

    // Length-prefixed, so no file or symbol can pass for another pair.
    public function keyOf(Finding $finding): ?string
    {
        $symbol = $this->symbolOf($finding);

        if (null === $symbol) {
            return null;
        }

        $file = $finding->file ?? '';

        return sprintf('%d:%s%d:%s', strlen($file), $file, strlen($symbol), $symbol);
    }

    // The last part of the claimed symbol (total of Cart::total()), because a caller names it in any qualified form.
    public function calledNameOf(Finding $finding): ?string
    {
        $symbol = $this->symbolOf($finding);

        return null === $symbol ? null : array_last(explode('::', $symbol));
    }

    // The rule the instructions file a missing production caller under, and wording that says nothing calls the symbol, because the same rule also covers options and abstractions that are no missing caller; null for a defect, a tagged risk or wording about a parameter or another part of the symbol, which no decision may move. Without its namespace, because one reviewer writes App\Cart::total() where another writes Cart->total.
    public function symbolOf(Finding $finding): ?string
    {
        $symbol = (string) preg_replace(['/\(\)$/', '/^.*\\\\/'], '', trim(str_replace('->', '::', $finding->symbol ?? ''), " \t`"));

        if ('' === $symbol || $finding->isTagged() || FindingKind::Logic === $finding->kind || 1 !== preg_match(self::RULE, $finding->requirement ?? '')) {
            return null;
        }

        return 1 === preg_match(sprintf(self::ABSENT_CALLER, $this->writtenFormsOf($symbol), self::GAP), $finding->text) && 1 !== preg_match(self::OTHER_SUBJECT, $finding->text) ? $symbol : null;
    }

    // Cart::total, Cart->total(), App\Cart::total or a bare total, in backticks or not, but never Invoice::total, because the absence must be said of this symbol.
    private function writtenFormsOf(string $symbol): string
    {
        $parts = array_map(static fn (string $part): string => preg_quote($part, '/'), explode('::', $symbol));
        $name = array_pop($parts);
        $owner = [] === $parts ? '' : '(?:(?:[\w\\\\]*\\\\)?'.implode('(?:::|->)', $parts).'(?:::|->))?';

        return '`?(?<![\w$\\\\:>])'.$owner.$name.'(?:\(\))?`?(?![\w:-])';
    }
}
