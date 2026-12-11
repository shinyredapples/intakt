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

        $braced = array_any($tokens, static fn (PhpToken $token, int $at): bool => $token->is(T_NAMESPACE) && isset($tokens[$at + 1]) && ($tokens[$at + 1]->is('{') || (isset($tokens[$at + 2]) && $tokens[$at + 2]->is('{'))));
        $imports = self::importsOf($tokens, $braced ? 1 : 0);

        return null === $imports ? null : new self(self::namespaceAfter($tokens, $namespaces[0] ?? null), $imports);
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
        $starts = self::statementStartsOf($tokens, $fileLevel);
        $uses = array_values(array_filter($starts, static fn (int $at): bool => $tokens[$at]->is(T_USE)));
        $firstCode = array_find($starts, static fn (int $at): bool => !$tokens[$at]->is([T_USE, T_NAMESPACE, T_DECLARE, '{', '}', ';']));

        if (null !== $firstCode && array_any($uses, static fn (int $at): bool => $at > $firstCode)) {
            return null;
        }

        return array_merge([], ...array_map(static fn (int $at): array => self::importedBy(self::statementAfter($tokens, $at)), $uses));
    }

    // The first token of each statement directly at the file's own level, counted by every brace, a string's interpolation too, so a brace inside a class body or a closure is never the file's level.
    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<int>
     */
    private static function statementStartsOf(array $tokens, int $fileLevel): array
    {
        $starts = [];
        $depth = 0;
        $opensStatement = true;

        foreach ($tokens as $at => $token) {
            if ($opensStatement && $fileLevel === $depth) {
                $starts[] = $at;
            }

            $depth += match (true) {
                $token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) => 1,
                $token->is('}') => -1,
                default => 0,
            };
            $opensStatement = $token->is([';', '{', '}']);
        }

        return $starts;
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

    /**
     * @param list<PhpToken> $tokens
     */
    private static function namespaceAfter(array $tokens, ?int $keyword): string
    {
        $name = null === $keyword ? null : ($tokens[$keyword + 1] ?? null);

        return null !== $name && $name->is([T_STRING, T_NAME_QUALIFIED]) ? $name->text : '';
    }
}
