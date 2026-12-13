<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Keeps the kind word the finding's text gives the name (empty when it gives none), because the kind decides which declaration disproves the claim; excluded, because it is built per finding, not by the container; only the tests build it until the verdict step that drops a refuted finding wires it in through issue #4848, so until then it drops no finding.
#[Exclude]
final readonly class MissingNameClaim
{
    // No "case": any wording about an enum case ("the case `Status::Closed` cannot be found", "there is no case `Status::Closed`") may mean a missing `match` or `switch` arm, which the enum's declaration cannot disprove, so such a text gives no claim.
    private const string KINDS = 'class|interface|trait|enum|method|function|constant|property|type';
    private const string UNDECLARED = 'does not exist|doesn\'t exist|is not (?:declared|defined)|is undeclared|is undefined|is nowhere declared|cannot be found|is not found';
    // Only beside a kind word, because "`parent::__construct()` is missing" usually means a missing call, which a declaration cannot disprove.
    private const string MISSING = 'is missing|is absent';
    private const string ABSENT_ADJECTIVES = 'undefined|undeclared|nonexistent|non-existent|missing';
    // A clause end or a place that means the whole head, because "missing from the authorization path" claims something else is missing, and the diff or the change are only the changed lines.
    private const string END = '(?:\s+(?:in|from)\s+(?:the\s+)?(?:head|checkout|codebase|repository|branch|project))?(?=\s*(?:[.,;!)]|$))';
    private const string DIAGNOSTIC = '/\b(?:errors?|exceptions?|warnings?|messages?|diagnostics?|reports?|reported|says|said|complains?|complained|throws?|threw|prints?|printed|logs?|logged|fails?|failed|failing)\b/i';
    private const string CONDITIONAL = '/\b(?:if|when|whenever|unless|should|would|could|might|may|in case|once|until|whether|suppose|assuming)\b/i';
    private const string JOINED_ALLEGATION = '/,|\b(?:and|but|also|while|although|though|yet|so|then|because|since|by|via|through|using|causing|leading|resulting|thereby|hence|therefore|thus|allowing|enabling|letting|making)\b/i';
    private const string NEGATION = '/\b(?:no|not|never|without|nor|nothing|nobody|none)\b|n\'t\b/i';
    // One subject before the verb (a listed PHP code noun, a code name or "the call to X"), because longer subjects carry their own allegations ("The handler that skips authorization calls"); a plain-word subject counts only when it is a listed PHP code noun, because any other word ("The JS", "The script", "The view") may name front-end code whose classes no PHP declaration can disprove; a test, fixture or double may use a missing name on purpose, so a subject that is one or whose name starts or holds such a word (`testHandlesUnavailableMethod`, `cart_test`, `CartFixture`) is no claim; no `implements`, because callsItUnimplemented already turns down any text that says "implement"; a code span counts as subject or receiver only when it is shaped like a PHP name (`Shop\Cart`, `Cart::save()`), because any other span (`class="Cart"`, `if ($guest)`) is no PHP code that uses the name; a word or name part counts only when it starts with a letter or `_`, as a PHP name does, because "`404` references" names a status code; a stylesheet, markup, template or data file has classes and names of its own (a CSS class `Cart`), which no PHP declaration can disprove.
    private const string USING_VERB = '/^(?![\s\S]*(?:(?<![a-z])(?:test|fixture|mock|stub|fake|spec|double|example|sample|snippet|demo|style|css|scss|sass|html|markup|template|twig|javascript|typescript|selector|xml|yaml|json)|(?-i:Test|Fixture|Mock|Stub|Fake|Spec)))\s*(?:(?:the|this|its|a|an)\s+)?(?:(?:'.self::CODE_NOUNS.')|'.self::CODE_NAME.'|calls?\s+to\s+(?:'.self::WORD.'|'.self::CODE_NAME.'))\s+(?:calls?|uses?|references?|refers?\s+to|instantiates?|extends?|imports?|requires?|type-hints?)\s+(?:(?:a|an|the)\s+)?$/i';
    private const string CODE_NOUNS = 'handler|controller|service|repository|command|query|listener|subscriber|middleware|factory|class|method|function|constructor|code|caller';
    private const string WORD = '[a-z_]\w*';
    private const string CODE_NAME = '`\\\\?(?:'.self::WORD.'\\\\)*'.self::WORD.'(?:::'.self::WORD.')?(?:\(\))?`';
    private const string HEAD_SUBJECT = '/^\s*(?:there\s+is|there\'s|the\s+(?:head|checkout|codebase|repository|branch|project)\s+(?:has|contains|declares|defines|holds))\s+$/i';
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

    // A target attached to any other claim, such as an authorization bypass in `Foo::save`, is no proof that the finding is wrong, so only the reviewer's own statement that the name is absent counts: quoted text is someone else's. The target keeps its leading separator, because in a namespaced file `Cart` and `\Cart` may name different classes.
    private static function claimedIn(string $text, string $target): ?self
    {
        [$value, $full, $last] = self::spellingsOf($target);
        $own = self::withoutQuotedText($text);

        if (self::saysItExists($own, $full, $last)) {
            return null;
        }

        foreach (self::absencePatterns($full, $last) as $pattern => $lead) {
            if (1 !== preg_match($pattern, $own, $match, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            [$before, $after] = self::aroundMatch($own, $match[0]);

            if (self::saysItIsUndeclared($match) && self::namesCode($match, $target) && self::marksTheCall($match, $target) && self::isTheReviewersClaim($lead, $before, $after) && !self::leavesTheOwnerOpen($before, $value, $match[0][0])) {
                return self::claim($target, self::kindWordOf($match), self::clauseEnding($before));
            }
        }

        return null;
    }

    // The last part alone ("save") is a plain word too ("returns before the missing save"), so the absence patterns let it count only beside a kind.
    /**
     * @return array{string, string, string}
     */
    private static function spellingsOf(string $target): array
    {
        $value = preg_replace('/\(\)$/', '', $target) ?? '';
        $called = str_ends_with($target, '()') ? '(?:\(\))?' : '';

        return [
            $value,
            self::spelledAsCode($value, $called),
            self::spelledAsCode(preg_replace('/^.*(?:::|\\\\)/', '', $value) ?? '', $called),
        ];
    }

    // In the target's own letter case, and with a call marker only when the target has one, because a class `helper` cannot disprove a claim about `helper()`.
    private static function spelledAsCode(string $name, string $called): string
    {
        return '`?(?<![\w\\\\:])(?-i:'.preg_quote($name, '/').')(?![\w\\\\:])'.$called.'`?';
    }

    // A word stands in for quoted text, so a quoted qualifier after the claim ("is undefined, ‘in the generated client’") still counts as more text.
    private static function withoutQuotedText(string $text): string
    {
        return preg_replace('/"[^"]*"|“[^”]*”|‘[^’]*’|(?<!\w)\'[^\']*\'(?!\w)/u', '"0"', $text) ?? '';
    }

    private static function saysItExists(string $own, string $full, string $last): bool
    {
        return 1 === preg_match('/(?:'.$full.'|'.$last.')\s+(?:exists|does exist|is (?:declared|defined|present))\b/i', $own);
    }

    // The same absence words also describe what a test simulates, a check looks for or a release lacks, so only a listed clause opener makes them the reviewer's claim about the head.
    /**
     * @return array<string, ?string>
     */
    private static function absencePatterns(string $full, string $last): array
    {
        $name = '(?:(?:'.self::kind('before').'\s+)?'.$full.'(?:\s+'.self::kind('after').')?|'.self::kind('beforeLast').'\s+'.$last.'|'.$last.'\s+'.self::kind('afterLast').')';

        return [
            '/(?:^|(?<=[.;:!?])\s+)(?:(?:the|a|an)\s+)?'.$name.'(?:\s+(?:that|which))?\s+(?:'.self::UNDECLARED.'|(?<missing>'.self::MISSING.'))'.self::END.'/i' => null,
            '/\b(?:'.self::ABSENT_ADJECTIVES.')\s+'.$name.self::END.'/i' => self::USING_VERB,
            '/\bno\s+'.self::kind('none').'\s+(?:named\s+|called\s+)?(?:'.$full.'|'.$last.')'.self::END.'/i' => self::HEAD_SUBJECT,
        ];
    }

    private static function kind(string $group): string
    {
        return '(?<'.$group.'>'.self::KINDS.')';
    }

    /**
     * @param array{string, int} $matched
     *
     * @return array{string, string}
     */
    private static function aroundMatch(string $own, array $matched): array
    {
        [$words, $offset] = $matched;

        return [substr($own, 0, $offset), substr($own, $offset + strlen($words))];
    }

    /**
     * @param array<int|string, array{string, int}> $match
     */
    private static function saysItIsUndeclared(array $match): bool
    {
        return '' === ($match['missing'][0] ?? '') || '' !== self::kindWordOf($match);
    }

    // A name counts when the text spells it as code or it is qualified, because a bare word ("Order does not exist", a capital at the start of a sentence too) is as likely a plain word; beside a kind word a capitalized bare name counts too ("no class named Thing"), but a lowercase one does not, because "the class map is missing" names a class map, not a class `map`.
    /**
     * @param array<int|string, array{string, int}> $match
     */
    private static function namesCode(array $match, string $target): bool
    {
        return str_contains($match[0][0], '`') || 1 === preg_match('/\\\\|::/', $target) || ('' !== self::kindWordOf($match) && 1 === preg_match('/^[A-Z]/', $target));
    }

    // A target's call marker counts only when the text writes it or says method or function, because "`Cart::STATUS` is undefined" with the target `Cart::STATUS()` may mean a constant, which a method declaration cannot disprove.
    /**
     * @param array<int|string, array{string, int}> $match
     */
    private static function marksTheCall(array $match, string $target): bool
    {
        return !str_ends_with($target, '()') || str_contains($match[0][0], '()') || in_array(self::kindWordOf($match), ['method', 'function'], true);
    }

    private static function isTheReviewersClaim(?string $lead, string $before, string $after): bool
    {
        return self::isLedBy($lead, $before) && self::isAsserted($before, $after);
    }

    private static function isLedBy(?string $lead, string $before): bool
    {
        return null === $lead || 1 === preg_match($lead, self::clauseEnding($before));
    }

    // Because a reported diagnostic or tool failure ("PHPStan fails on an undefined method"), a negation ("there is no missing class"), a hypothetical ("if the loader meets a missing class") or a question ("The `Cart` class is missing...?") is not the reviewer saying the name is absent.
    private static function isAsserted(string $before, string $after): bool
    {
        $clause = self::clauseEnding($before);

        return self::isAloneInText($before, $clause, $after)
            && !str_contains($after, '?')
            && 1 !== preg_match(self::DIAGNOSTIC, $before)
            && 1 !== preg_match(self::JOINED_ALLEGATION, $clause)
            && 1 !== preg_match(self::NEGATION, $clause)
            && 1 !== preg_match(self::CONDITIONAL, $clause);
    }

    // Because a match on the last part alone ("a missing method `save`") leaves the owner to the reviewer's words, it counts only when its clause names the target's owner, spelled as the target spells it, as the receiver of the call ("The call to `Cart` uses") and no other code name ("`OtherCart` or OtherCart uses") that may be the owner it means; an owner as the subject ("`Cart` calls") is the caller, and the receiver may be any dependency. A short owner ("`Cart`" for `Shop\Cart`) does not count, because an import may make it another class.
    private static function leavesTheOwnerOpen(string $before, string $value, string $matched): bool
    {
        if (str_contains($matched, $value)) {
            return false;
        }

        // Because a namespace is no receiver, a name beside "Cart" says nothing about which `Cart\Thing` it means.
        if (!str_contains($value, '::')) {
            return true;
        }

        $owner = preg_replace('/::[^:]*$/', '', $value) ?? '';

        $clause = self::clauseEnding($before);
        $receiver = '`?(?<![\w\\\\])(?-i:'.preg_quote($owner, '/').')(?![\w\\\\])`?';

        if (1 !== preg_match('/\bcalls?\s+to\s+'.$receiver.'\s/i', $clause)) {
            return true;
        }

        preg_match_all('/`([^`]*)`/', $clause, $spans);
        $plain = preg_replace(['/`[^`]*`/', '/'.$receiver.'/'], '', $clause) ?? '';

        if (1 === preg_match('/(?<!^)(?<!\.\s)\b\w*[A-Z]\w*/', ltrim($plain))) {
            return true;
        }

        return array_any($spans[1], static fn (string $span): bool => $span !== $owner);
    }

    // Because finding a declaration disproves only the absence claim, a finding that says anything more must stay for the verdict step: another sentence ("The handler also skips authorization."), the rest of the claim's own sentence (", and the handler skips authorization", ", so the call fails", ", on `OtherCart`") or the source it names (", according to the analyzer").
    private static function isAloneInText(string $before, string $clause, string $after): bool
    {
        $outside = substr($before, 0, strlen($before) - strlen($clause)).$after;

        return 1 !== preg_match('/\w/u', $outside);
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

    private static function clauseEnding(string $before): string
    {
        return preg_replace('/^.*[.;:!?](?:\s+|$)/s', '', $before) ?? '';
    }

    // Only a class can be instantiated, so an instantiated name is a class claim, and a member target (`Thing::create()`) or one the text calls an interface, trait, enum or member is no claim, because no declaration of that kind could disprove it. Otherwise a name with no kind word and no call marker ("`Thing` does not exist", "`DEBUG` is undefined") may be a function or a constant as well as a class, so no class-like declaration could settle it.
    private static function claim(string $target, string $kind, string $clause): ?self
    {
        if (1 === preg_match('/\binstantiates?\s+(?:(?:a|an|the)\s+)?(?:(?:'.self::ABSENT_ADJECTIVES.')\s+)?(?:type\s+)?$/i', $clause)) {
            return in_array($kind, ['', 'type', 'class'], true) && 1 !== preg_match('/::|\(\)$/', $target) ? new self($target, 'class') : null;
        }

        return '' === $kind && !str_ends_with($target, '()') ? null : new self($target, $kind);
    }
}
