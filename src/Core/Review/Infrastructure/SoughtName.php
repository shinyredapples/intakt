<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The name a finding claims is missing, split into the scope it names, so only a declaration in that scope refutes it; excluded, because it is built per search, not by the container.
#[Exclude]
final readonly class SoughtName
{
    private const string NAME = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*';
    private const string CALL_PARENTHESES = '()';

    private function __construct(
        public string $name,
        private ?string $namespace,
        private ?string $owner,
    ) {
    }

    // Null for a value no declaration can carry, such as a sentence, a path or a variable, so it is never searched for and never refutes.
    public static function of(string $value): ?self
    {
        $plain = ltrim(trim($value), '\\');
        $plain = str_ends_with($plain, self::CALL_PARENTHESES) ? substr($plain, 0, -strlen(self::CALL_PARENTHESES)) : $plain;

        if (1 === preg_match('/^((?:'.self::NAME.'\\\\)*)('.self::NAME.')::('.self::NAME.')$/', $plain, $member)) {
            return new self($member[3], self::namespaceOf($member[1]), $member[2]);
        }

        if (1 === preg_match('/^((?:'.self::NAME.'\\\\)*)('.self::NAME.')$/', $plain, $declared)) {
            return new self($declared[2], self::namespaceOf($declared[1]), null);
        }

        return null;
    }

    // A plain name in any scope, a qualified one only at the top of its namespace, and a member only in its class, interface, trait or enum, because a finding that names a scope claims only that declaration is missing.
    /**
     * @param array{namespace: string, owner: ?string, name: string, line: int} $declaration
     */
    public function isDeclaredBy(array $declaration): bool
    {
        if ($declaration['name'] !== $this->name || !$this->inNamespace($declaration['namespace'])) {
            return false;
        }

        if (null !== $this->owner) {
            return $declaration['owner'] === $this->owner;
        }

        return null === $this->namespace || null === $declaration['owner'];
    }

    private static function namespaceOf(string $prefix): ?string
    {
        return '' === $prefix ? null : rtrim($prefix, '\\');
    }

    private function inNamespace(string $namespace): bool
    {
        return null === $this->namespace || $namespace === $this->namespace;
    }
}
