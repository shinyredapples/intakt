<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Domain\MissingNameClaim;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The class-like a finding claims is missing, or the member of one, resolved to its fully qualified name, so only a declaration of that very kind in that very scope refutes it; excluded, because it is built per search, not by the container.
/**
 * @phpstan-import-type Declaration from PhpDeclarations
 */
#[Exclude]
final readonly class SoughtName
{
    private const string NAME = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';
    private const string CALL_PARENTHESES = '()';
    private const string SEPARATOR = '\\';
    // Kept apart from the keywords, because "type" names no keyword and so any class-like, and a claim without a kind word may mean any declaration of the target's shape.
    private const string ANY_CLASS_LIKE = 'type';
    private const string ANY_KIND = '';
    // Mapped to the declaration kinds the head records, because a word without one, such as "property", must prove nothing.
    private const array MEMBER_KINDS = [
        'method' => PhpDeclarations::FUNCTION_KIND,
        'function' => PhpDeclarations::FUNCTION_KIND,
        'constant' => PhpDeclarations::CONSTANT_KIND,
        'case' => PhpDeclarations::CASE_KIND,
    ];

    private function __construct(
        public string $name,
        private string $classLike,
        private ?string $member,
        private bool $call,
        private string $kind,
    ) {
    }

    // Null for a claim whose target is not certain: a sentence, a path, a variable, a bare function, a bare class name without a PHP file of the head to resolve it in, because the same short name may be declared in another namespace by a fixture or a test, or a kind word that does not fit the target's shape ("missing class `Cart::save`").
    public static function of(MissingNameClaim $claim, ?PhpNameScope $scope): ?self
    {
        $kind = $claim->kind;
        $plain = trim($claim->name);
        $call = str_ends_with($plain, self::CALL_PARENTHESES);
        $plain = $call ? substr($plain, 0, -strlen(self::CALL_PARENTHESES)) : $plain;
        [$class, $member] = 1 === preg_match('/^(.+)::('.self::NAME.')$/', $plain, $parts) ? [$parts[1], $parts[2]] : [$plain, null];

        if (1 !== preg_match('/^\\\\?(?:'.self::NAME.'\\\\)*'.self::NAME.'$/', $class) || ($call && null === $member) || !self::fits($kind, $member)) {
            return null;
        }

        $resolved = self::resolved($class, $scope);

        return null === $resolved ? null : new self($member ?? self::shortOf($resolved), $resolved, $member, $call, $kind);
    }

    // A class-like only as a class, interface, trait or enum and only of the kind the finding names, a member only in its own class-like and of the named kind, and a call only as a method with a body, because each claims exactly that declaration is missing; a conditional one matches too, so it still counts against the one declaration a refutation needs.
    /**
     * @param Declaration $declaration
     */
    public function isDeclaredBy(array $declaration): bool
    {
        if (null === $this->member) {
            return in_array($declaration['kind'], PhpDeclarations::CLASS_LIKE_KINDS, true)
                && in_array($this->kind, [self::ANY_KIND, self::ANY_CLASS_LIKE, $declaration['kind']], true)
                && $this->qualified($declaration['namespace'], $declaration['name']) === $this->classLike;
        }

        return null !== $declaration['owner']
            && $this->qualified($declaration['namespace'], $declaration['owner']) === $this->classLike
            && $declaration['name'] === $this->member
            && (!$this->call || PhpDeclarations::FUNCTION_KIND === $declaration['kind'])
            && (self::ANY_KIND === $this->kind || self::MEMBER_KINDS[$this->kind] === $declaration['kind']);
    }

    private static function fits(string $kind, ?string $member): bool
    {
        return match (true) {
            self::ANY_KIND === $kind => true,
            self::ANY_CLASS_LIKE === $kind, in_array($kind, PhpDeclarations::CLASS_LIKE_KINDS, true) => null === $member,
            isset(self::MEMBER_KINDS[$kind]) => null !== $member,
            default => false,
        };
    }

    // A qualified name as written from the global namespace, because a reviewer that names a namespace means that one; a bare one as PHP resolves it in the cited file.
    private static function resolved(string $class, ?PhpNameScope $scope): ?string
    {
        if (str_contains($class, self::SEPARATOR)) {
            return ltrim($class, self::SEPARATOR);
        }

        return $scope?->resolved($class);
    }

    private static function shortOf(string $qualified): string
    {
        return array_last(explode(self::SEPARATOR, $qualified));
    }

    private function qualified(string $namespace, string $name): string
    {
        return '' === $namespace ? $name : $namespace.self::SEPARATOR.$name;
    }
}
