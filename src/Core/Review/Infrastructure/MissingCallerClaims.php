<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;

// By rule, file and symbol only, never by line or wording, because a reviewer raises the same missing caller again at a moved line, in other words and under a new id.
final readonly class MissingCallerClaims
{
    private const string RULE = '/\bno\s+overengineering\b/i';
    // Wording that says the symbol has no caller, never a mere word about calling, because "Cart::total calls an adapter" or "an unused parameter" under the same rule is another claim that keeps its severity.
    private const string ABSENT_CALLER = '/\b(?:no|nothing|nobody)\b(?:\s+\S+){0,4}?\s+(?:calls|uses|invokes|reaches)\b'
        .'|\bno\s+(?:production\s+)?(?:callers?|call\s+sites?|usages?)\b'
        .'|\b(?:without|lacks?|lacking|missing)\s+(?:an?\s+|any\s+)?(?:production\s+)?(?:callers?|call\s+sites?)\b'
        .'|\b(?:never|not)\s+(?:yet\s+)?(?:called|used|invoked|wired)\b'
        .'|\b(?:is|are|stays?|remains?)\s+(?:still\s+)?unused\b/i';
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

        return 1 === preg_match(self::ABSENT_CALLER, $finding->text) && 1 !== preg_match(self::OTHER_SUBJECT, $finding->text) ? $symbol : null;
    }
}
