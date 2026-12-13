<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;

// By rule, file and symbol only, never by line or wording, because a reviewer raises the same missing caller again at a moved line, in other words and under a new id.
final readonly class MissingCallerClaims
{
    private const string RULE = '/\bno\s+overengineering\b/i';
    private const string CALLER_WORDS = '/\b(?:call(?:s|ed|er|ers|ing)?|unused|never\s+used)\b/i';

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

    // The last part of the claimed symbol (total of Cart::total()), because a decision and a caller name it in any qualified form.
    public function calledNameOf(Finding $finding): ?string
    {
        $symbol = $this->symbolOf($finding);

        return null === $symbol ? null : array_last(explode('::', $symbol));
    }

    // The rule the instructions file a missing production caller under, and a word about calling in the text, because the same rule also covers options and abstractions that are no missing caller; null for a defect or a tagged risk, which no decision may move. Without its namespace, because one reviewer writes App\Cart::total() where another writes Cart->total.
    private function symbolOf(Finding $finding): ?string
    {
        $symbol = (string) preg_replace(['/\(\)$/', '/^.*\\\\/'], '', trim(str_replace('->', '::', $finding->symbol ?? ''), " \t`"));

        if ('' === $symbol || $finding->isTagged() || FindingKind::Logic === $finding->kind) {
            return null;
        }

        return 1 === preg_match(self::RULE, $finding->requirement ?? '') && 1 === preg_match(self::CALLER_WORDS, $finding->text) ? $symbol : null;
    }
}
