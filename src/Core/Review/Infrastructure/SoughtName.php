<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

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

    private function __construct(
        public string $name,
        private string $classLike,
        private ?string $member,
        private bool $call,
    ) {
    }

    // Null for a claim whose target is not certain: a sentence, a path, a variable, a bare function, or a bare class name without a PHP file of the head to resolve it in, because the same short name may be declared in another namespace by a fixture or a test.
    public static function of(string $value, ?PhpNameScope $scope): ?self
    {
        $plain = trim($value);
        $call = str_ends_with($plain, self::CALL_PARENTHESES);
        $plain = $call ? substr($plain, 0, -strlen(self::CALL_PARENTHESES)) : $plain;
        [$class, $member] = 1 === preg_match('/^(.+)::('.self::NAME.')$/', $plain, $parts) ? [$parts[1], $parts[2]] : [$plain, null];

        if (1 !== preg_match('/^\\\\?(?:'.self::NAME.'\\\\)*'.self::NAME.'$/', $class) || ($call && null === $member)) {
            return null;
        }

        $resolved = self::resolved($class, $scope);

        return null === $resolved ? null : new self($member ?? self::shortOf($resolved), $resolved, $member, $call);
    }

    // A class-like only as a class, interface, trait or enum, a member only in its own class-like, and a call only as a method with a body, because each claims exactly that declaration is missing; a conditional one matches too, so it still counts against the one declaration a refutation needs.
    /**
     * @param Declaration $declaration
     */
    public function isDeclaredBy(array $declaration): bool
    {
        if (null === $this->member) {
            return PhpDeclarations::CLASS_LIKE_KIND === $declaration['kind'] && $this->qualified($declaration['namespace'], $declaration['name']) === $this->classLike;
        }

        return null !== $declaration['owner']
            && $this->qualified($declaration['namespace'], $declaration['owner']) === $this->classLike
            && $declaration['name'] === $this->member
            && (!$this->call || PhpDeclarations::FUNCTION_KIND === $declaration['kind']);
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
