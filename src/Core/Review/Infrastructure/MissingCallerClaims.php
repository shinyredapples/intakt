<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;

// By rule, file and symbol only, never by line or wording, because a reviewer raises the same missing caller again at a moved line, in other words and under a new id.
final readonly class MissingCallerClaims
{
    private const string RULE = '/\bno\s+overengineering\b/i';
    // The whole finding text is one of a few fixed sentences, with the symbol right beside the absence and nothing after it but "in production", the line or "yet", because a second sentence ("Nothing calls Cart::total. It also drops the discount.") or other words ("The result of Cart::total is unused") may say a defect that must keep its severity; any other wording counts at the reviewer's severity. %1$s is the symbol in any of its written forms.
    private const string ABSENT_CALLER = '/\A\s*(?:(?:nothing|no\s+production\s+code)\s+calls\s+%1$s'
        .'|no\s+(?:production\s+)?callers?\s+of\s+%1$s'
        .'|%1$s\s+has\s+no\s+(?:production\s+)?callers?'
        .'|%1$s\s+is\s+never\s+called'
        .'|%1$s\s+is\s+unused)'
        .'(?:\s+in\s+production)?(?:\s+at\s+line\s+\d+)?(?:\s+yet)?\s*\.?\s*\z/i';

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

    // Without its namespace, because one reviewer writes App\Cart::total() where another writes Cart->total, and the key holds the file that tells the classes apart.
    public function symbolOf(Finding $finding): ?string
    {
        $qualified = $this->qualifiedSymbolOf($finding);

        return null === $qualified ? null : (string) preg_replace('/^.*\\\\/', '', $qualified);
    }

    // With the namespace the reviewer wrote, because a decision that names Sales\Cart::total moves nothing of Billing\Cart::total. Null for another rule, a defect, a tagged risk or any other wording, which no decision may move.
    public function qualifiedSymbolOf(Finding $finding): ?string
    {
        $symbol = ltrim((string) preg_replace('/\(\)$/', '', trim(str_replace('->', '::', $finding->symbol ?? ''), " \t`")), '\\');
        $bare = (string) preg_replace('/^.*\\\\/', '', $symbol);

        if ('' === $bare || $finding->isTagged() || FindingKind::Logic === $finding->kind || 1 !== preg_match(self::RULE, $finding->requirement ?? '')) {
            return null;
        }

        return 1 === preg_match(sprintf(self::ABSENT_CALLER, $this->writtenFormsOf($bare)), $finding->text) ? $symbol : null;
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
