<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use ParseError;
use PhpToken;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The namespace and class imports of the file a finding cites, read from PHP's own tokens, so a bare class name resolves to the class PHP itself would load there; excluded, because it is built per finding, not by the container.
#[Exclude]
final readonly class PhpNameScope
{
    private const string SEPARATOR = '\\';

    // Each import's qualified name under its lower-case alias, because PHP matches an alias in any letter case.
    /**
     * @param array<string, string> $imports
     */
    private function __construct(
        private string $namespace,
        private array $imports,
    ) {
    }

    // Null for a file that does not parse, declares more than one namespace or imports a class below other code, because then the scope of a name in it is not certain.
    public static function of(string $code): ?self
    {
        try {
            $tokens = array_values(array_filter(PhpToken::tokenize($code, TOKEN_PARSE), static fn (PhpToken $token): bool => !$token->isIgnorable()));
        } catch (ParseError) {
            return null;
        }

        $namespaces = array_keys(array_filter($tokens, static fn (PhpToken $token): bool => $token->is(T_NAMESPACE)));

        if (count($namespaces) > 1) {
            return null;
        }

        $namespace = isset($namespaces[0], $tokens[$namespaces[0] + 1]) && $tokens[$namespaces[0] + 1]->is([T_STRING, T_NAME_QUALIFIED]) ? $tokens[$namespaces[0] + 1]->text : '';
        $braced = array_any($tokens, static fn (PhpToken $token, int $at): bool => $token->is(T_NAMESPACE) && isset($tokens[$at + 1]) && ($tokens[$at + 1]->is('{') || (isset($tokens[$at + 2]) && $tokens[$at + 2]->is('{'))));

        $imports = self::importsOf($tokens, $braced ? 1 : 0);

        return null === $imports ? null : new self($namespace, $imports);
    }

    public function resolved(string $name): string
    {
        return $this->imports[strtolower($name)] ?? ('' === $this->namespace ? $name : $this->namespace.self::SEPARATOR.$name);
    }

    // Only a use statement that opens a statement at the file's own level, because a use inside a class body imports a trait and one after a closure's parameters captures variables; null when one follows other code, because PHP resolves a name above an import without it, and the cited line may be above it.
    /**
     * @param list<PhpToken> $tokens
     *
     * @return ?array<string, string>
     */
    private static function importsOf(array $tokens, int $fileLevel): ?array
    {
        $imports = [];
        $depth = 0;
        $opensStatement = true;
        $belowCode = false;

        foreach ($tokens as $at => $token) {
            $atFileLevel = $opensStatement && $fileLevel === $depth;
            $depth += match (true) {
                $token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) => 1,
                $token->is('}') => -1,
                default => 0,
            };
            $opensStatement = $token->is([';', '{', '}']);

            if (!$atFileLevel) {
                continue;
            }

            if ($token->is(T_USE)) {
                if ($belowCode) {
                    return null;
                }

                $imports = [...$imports, ...self::importedBy(self::statementAfter($tokens, $at))];

                continue;
            }

            $belowCode = $belowCode || !$token->is([T_NAMESPACE, T_DECLARE, '{', '}', ';']);
        }

        return $imports;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function statementAfter(array $tokens, int $at): string
    {
        $texts = [];

        for ($next = $at + 1; isset($tokens[$next]) && !$tokens[$next]->is(';'); ++$next) {
            $texts[] = $tokens[$next]->text;
        }

        return (string) preg_replace('/\s*\\\\\s*/', self::SEPARATOR, implode(' ', $texts));
    }

    // A function or constant import names no class, in a group too, so it never resolves a class name.
    /**
     * @return array<string, string>
     */
    private static function importedBy(string $statement): array
    {
        if (1 === preg_match('/^(?:function|const)\s/i', $statement)) {
            return [];
        }

        [$prefix, $items] = 1 === preg_match('/^([^{]*)\{(.*)\}$/s', $statement, $group) ? [$group[1], $group[2]] : ['', $statement];
        $imports = [];

        foreach (explode(',', $items) as $item) {
            if (1 === preg_match('/^\s*\\\\?(\S+?)(?:\s+as\s+(\S+))?\s*$/i', $item, $import)) {
                $qualified = ltrim($prefix.$import[1], self::SEPARATOR);
                $imports[strtolower($import[2] ?? array_last(explode(self::SEPARATOR, $qualified)))] = $qualified;
            }
        }

        return $imports;
    }
}
