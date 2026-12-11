<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A finding's claim that a name is missing, with the kind word its text gives the name ("class", "method"; empty when it gives none), because the kind decides which declaration disproves the claim; a value built per finding, not a service.
#[Exclude]
final readonly class MissingNameClaim
{
    private const string KINDS = 'class|interface|trait|enum|method|function|constant|property|type|case';
    private const string ABSENT = '(?:does not exist|doesn\'t exist|is not (?:declared|defined)|is undeclared|is undefined|is missing|is absent|is nowhere declared|cannot be found|is not found)';
    // A clause end or a place that means the whole head, because "missing from the authorization path" claims something else is missing, and the diff or the change are only the changed lines.
    private const string END = '(?=\s*(?:[.,;!)]|$)|\s+(?:in|from)\s+(?:the\s+)?(?:head|checkout|codebase|repository|branch|project)(?=\s*(?:[.,;!)]|$)))';
    private const string DIAGNOSTIC = '/\b(?:errors?|exceptions?|warnings?|messages?|diagnostics?|reports?|reported|says|said|complains?|complained|throws?|threw|prints?|printed|logs?|logged|fails?|failed|failing)\b/i';
    // After the match only a source named for the claim counts, because "so the call fails" states a consequence of the absence.
    private const string ATTRIBUTION = '/\b(?:according to|as (?:reported|flagged|shown) by|per|diagnostics?|errors?|warnings?|messages?|reports?|reported|says|said)\b/i';
    private const string CONDITIONAL = '/\b(?:if|when|whenever|unless|should|would|could|might|may|in case|once|until|whether|suppose|assuming)\b/i';
    private const string NEGATION = '/\b(?:no|not|never|without|nor)\b|n\'t\b/i';
    private const array KIND_GROUPS = ['before', 'after', 'beforeLast', 'afterLast', 'none'];

    public function __construct(
        public string $name,
        public string $kind,
    ) {
    }

    // Null for any wording this does not recognize, so an unrecognized finding stays for the verdict step: the parser may only fail closed. A declaration proves only that a name exists, so a finding that calls the name not implemented, unimplemented or lacking an implementation makes no claim here.
    public static function of(Finding $finding): ?self
    {
        $target = $finding->search_target;

        if (!$target instanceof SearchTarget || SearchTargetKind::Name !== $target->kind || self::callsItUnimplemented($finding->text)) {
            return null;
        }

        return self::claimedIn($finding->text, $target->value);
    }

    private static function callsItUnimplemented(string $text): bool
    {
        return 1 === preg_match('/implement/i', $text);
    }

    // A target attached to any other claim, such as an authorization bypass in `Foo::save`, is no proof that the finding is wrong, so only the reviewer's own statement that the name is absent counts: quoted text is someone else's.
    private static function claimedIn(string $text, string $target): ?self
    {
        $value = preg_replace('/\(\)$/', '', ltrim($target, '\\')) ?? '';
        $called = str_ends_with($target, '()');
        $full = self::spelledAsCode($value, $called);
        // The last part alone ("save") is a plain word too ("returns before the missing save"), so it counts only beside a kind.
        $last = self::spelledAsCode(preg_replace('/^.*(?:::|\\\\)/', '', $value) ?? '', $called);
        $own = preg_replace('/"[^"]*"|“[^”]*”|(?<!\w)\'[^\']*\'(?!\w)/u', '""', $text) ?? '';

        if (1 === preg_match('/(?:'.$full.'|'.$last.')\s+(?:exists|does exist|is (?:declared|defined|present))\b/i', $own)) {
            return null;
        }

        foreach (self::absencePatterns($full, $last) as $pattern) {
            if (1 !== preg_match($pattern, $own, $match, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $before = substr($own, 0, $match[0][1]);
            $after = substr($own, $match[0][1] + strlen($match[0][0]));

            if (!self::isAloneInText($before, $after)) {
                return null;
            }

            if (self::isAsserted($before, $after)) {
                return new self($target, self::kindWordOf($match));
            }
        }

        return null;
    }

    // In the target's own letter case, because "the order does not exist" says nothing about the class `Order`.
    // The call marker counts only when the target carries it, because a class named `helper` cannot disprove a claim about the call `helper()`.
    private static function spelledAsCode(string $name, bool $called): string
    {
        return '`?(?<![\w\\\\:])(?-i:'.preg_quote($name, '/').')(?![\w\\\\:])'.($called ? '(?:\(\))?' : '').'`?';
    }

    /**
     * @return list<string>
     */
    private static function absencePatterns(string $full, string $last): array
    {
        $name = '(?:(?:'.self::kind('before').'\s+)?'.$full.'(?:\s+'.self::kind('after').')?|'.self::kind('beforeLast').'\s+'.$last.'|'.$last.'\s+'.self::kind('afterLast').')';

        return [
            '/(?:^|(?<=[.;:!?])\s+)(?:(?:the|a|an)\s+)?'.$name.'(?:\s+(?:that|which))?\s+'.self::ABSENT.self::END.'/i',
            '/(?:\b(?:undefined|undeclared|nonexistent|non-existent|missing)\s+'.$name.'|\bno\s+'.self::kind('none').'\s+(?:named\s+|called\s+)?(?:'.$full.'|'.$last.'))'.self::END.'/i',
        ];
    }

    private static function kind(string $group): string
    {
        return '(?<'.$group.'>'.self::KINDS.')';
    }

    // Because a reported diagnostic, before or after the match, or tool failure ("PHPStan fails on an undefined method"), a negation ("there is no missing class") or a hypothetical is not the reviewer saying the name is absent.
    private static function isAsserted(string $before, string $after): bool
    {
        return 1 !== preg_match(self::DIAGNOSTIC, $before)
            && 1 !== preg_match(self::ATTRIBUTION, self::sentenceStart($after))
            && 1 !== preg_match(self::NEGATION, self::clauseEnding($before))
            && !self::isConditional($before, $after);
    }

    // Because finding a declaration disproves only the absence claim, a finding that also alleges something else ("The handler also skips authorization.") must stay for the verdict step.
    private static function isAloneInText(string $before, string $after): bool
    {
        $outside = substr($before, 0, strlen($before) - strlen(self::clauseEnding($before))).substr($after, strlen(self::sentenceStart($after)));

        return 1 !== preg_match('/\w/u', $outside);
    }

    private static function sentenceStart(string $after): string
    {
        return preg_replace('/[.;:!?](?:\s.*)?$/s', '', $after) ?? '';
    }

    private static function clauseEnding(string $before): string
    {
        return preg_replace('/^.*[.;:!?](?:\s+|$)/s', '', $before) ?? '';
    }

    // Because a hypothetical ("if the loader meets a missing class") describes a failure path, which finding a declaration does not disprove; only the sentence around the match counts, before it and after it ("a missing class Foo, if the fallback is enabled").
    private static function isConditional(string $before, string $after): bool
    {
        $sentence = self::clauseEnding($before).' '.self::sentenceStart($after);

        return 1 === preg_match(self::CONDITIONAL, $sentence);
    }

    /**
     * @param array<int|string, array{string, int}> $match
     */
    private static function kindWordOf(array $match): string
    {
        $words = array_filter(
            array_map(static fn (string $group): string => $match[$group][0] ?? '', self::KIND_GROUPS),
            static fn (string $word): bool => '' !== $word,
        );

        return strtolower(array_first($words) ?? '');
    }
}
