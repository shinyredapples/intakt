<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Domain\MissingNameClaim;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The class-like a finding claims is missing, or the member of one, kept as the finding spells it, so a search can resolve it in the cited file and accept only a declaration of that very kind; excluded, because it is built per search, not by the container; only the tests build it until the verdict step uses it (issue #4848).
#[Exclude]
final readonly class SoughtName
{
    private const string NAME = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';
    private const string CALL_PARENTHESES = '()';
    // Kept apart from the class-like keywords, because "type" names no keyword and so any class-like, and a claim without a kind word may mean any declaration of the target's shape.
    private const string ANY_CLASS_LIKE = 'type';
    private const string ANY_KIND = '';
    private const array CLASS_LIKE_KINDS = ['class', 'interface', 'trait', 'enum'];
    // Only the member words a declaration can prove, because a word such as "property" names nothing the head records as a declaration.
    private const array MEMBER_KINDS = ['method', 'function', 'constant'];
    private const array STANDALONE_KINDS = ['function', 'constant'];
    // A call marker names a callable, which a constant declaration cannot disprove.
    private const array NEVER_CALLED_KINDS = ['constant'];
    // Because they stand for the class a call is made from, they name no declaration of their own, with a leading separator too (`\self`).
    private const array RELATIVE_CLASS_LIKES = ['self', 'parent', 'static'];

    private function __construct(
        public string $classLike,
        public ?string $member,
        public bool $call,
        public string $kind,
    ) {
    }

    // Null for a claim whose target is no PHP name or whose kind word does not fit its shape, because none of them names one declaration to look for.
    public static function of(MissingNameClaim $claim): ?self
    {
        $plain = trim($claim->name);
        $call = str_ends_with($plain, self::CALL_PARENTHESES);
        $plain = $call ? substr($plain, 0, -strlen(self::CALL_PARENTHESES)) : $plain;
        [$classLike, $member] = 1 === preg_match('/^(.+)::('.self::NAME.')$/', $plain, $parts) ? [$parts[1], $parts[2]] : [$plain, null];

        // Because "`Cart::STATUS` is undefined" with no kind word and no call marker may mean a constant, which a method of that name does not disprove.
        $isUnmarkedMember = self::ANY_KIND === $claim->kind && null !== $member && !$call;
        // Because "`DEBUG` is undefined" with no kind word may mean a function or a constant, which a class of that name does not disprove.
        $isUnmarkedName = self::ANY_KIND === $claim->kind && null === $member && !$call;

        if (!self::isClassLikeName($classLike) || ($call && null === $member && 'function' !== $claim->kind) || !self::fits($claim->kind, $member) || $isUnmarkedMember || $isUnmarkedName || ($call && in_array($claim->kind, self::NEVER_CALLED_KINDS, true))) {
            return null;
        }

        return new self($classLike, $member, $call, $claim->kind);
    }

    // A function or constant with no owner, as `helper()` or `DEBUG` in a claim that says so by its kind word.
    public function isStandalone(): bool
    {
        return null === $this->member && in_array($this->kind, self::STANDALONE_KINDS, true);
    }

    private static function isClassLikeName(string $name): bool
    {
        return 1 === preg_match('/^\\\\?(?:'.self::NAME.'\\\\)*'.self::NAME.'$/', $name) && !in_array(strtolower(ltrim($name, '\\')), self::RELATIVE_CLASS_LIKES, true);
    }

    private static function fits(string $kind, ?string $member): bool
    {
        return match (true) {
            self::ANY_KIND === $kind => true,
            self::ANY_CLASS_LIKE === $kind, in_array($kind, self::CLASS_LIKE_KINDS, true) => null === $member,
            in_array($kind, self::STANDALONE_KINDS, true) => true,
            in_array($kind, self::MEMBER_KINDS, true) => null !== $member,
            default => false,
        };
    }
}
