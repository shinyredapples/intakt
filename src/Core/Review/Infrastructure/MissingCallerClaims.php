<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;

// By rule, file and symbol only, never by line or wording, because a reviewer raises the same missing caller again at a moved line, in other words and under a new id.
final readonly class MissingCallerClaims
{
    private const string RULE = '/\bno\s+overengineering\b/i';
    // A few fixed sentences, each a whole sentence, with the symbol right beside the absence and nothing after it but "in production", the line or "yet", because "Cart::total calls an adapter", "The result of Cart::total is unused" or "Cart::total exposes a formatter is unused" under the same rule is another claim that keeps its severity; any other wording counts at the reviewer's severity. %1$s is the symbol in any of its written forms.
    private const string ABSENT_CALLER = '/^\s*(?:(?:still\s+)?(?:nothing|nobody|no\s+production\s+code)\s+(?:calls|uses|invokes)\s+(?:the\s+)?%1$s'
        .'|(?:there\s+(?:is|are)\s+)?(?:still\s+)?no\s+(?:production\s+)?(?:callers?|call\s+sites?)\s+(?:of|for)\s+(?:the\s+)?%1$s'
        .'|%1$s\s+(?:has|have)\s+no\s+(?:production\s+)?(?:callers?|call\s+sites?)'
        .'|%1$s\s+(?:lacks|is\s+missing)\s+an?\s+(?:production\s+)?caller'
        .'|%1$s\s+is\s+(?:never|not)\s+called'
        .'|%1$s\s+is\s+unused)'
        .'(?:\s+(?:in|from)\s+production(?:\s+code)?)?(?:\s+(?:at|on)\s+line\s+\d+)?(?:\s+yet)?\s*[.;!]?\s*$/i';
    private const string SENTENCE_END = '/(?<=[.!?;])\s+/';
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

        return $this->saysNothingCalls($finding->text, $symbol) && 1 !== preg_match(self::OTHER_SUBJECT, $finding->text) ? $symbol : null;
    }

    private function saysNothingCalls(string $text, string $symbol): bool
    {
        $claim = sprintf(self::ABSENT_CALLER, $this->writtenFormsOf($symbol));
        $sentences = preg_split(self::SENTENCE_END, $text);

        return array_any(false === $sentences ? [] : $sentences, static fn (string $sentence): bool => 1 === preg_match($claim, $sentence));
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
