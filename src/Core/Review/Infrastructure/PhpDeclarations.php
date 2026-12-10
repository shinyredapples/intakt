<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use ParseError;
use PhpToken;

// The names a PHP file declares, read from PHP's own tokens and never by loading the code, so a call, an import, a comment or a string never counts as a declaration.
final readonly class PhpDeclarations
{
    private const array CLASS_LIKE = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];
    private const array OPENING_BRACES = ['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
    // An owner no sought name can carry, so a member of an anonymous class is found only by its plain name.
    private const string ANONYMOUS = '';

    /**
     * @return list<array{namespace: string, owner: ?string, name: string, line: int}>
     */
    public function in(string $code): array
    {
        $tokens = $this->significantTokensOf($code);
        $namespace = '';
        $owners = [];
        $pendingOwner = null;
        $found = [];

        foreach ($tokens as $at => $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespace = $this->namespaceAfter($tokens, $at);
            } elseif ($token->is(self::OPENING_BRACES)) {
                $owners[] = $token->is('{') ? $pendingOwner : null;
                $pendingOwner = $token->is('{') ? null : $pendingOwner;
            } elseif ($token->is('}')) {
                array_pop($owners);
            } elseif ($token->is(self::CLASS_LIKE)) {
                $name = $this->nameAfter($tokens, $at);
                $pendingOwner = $name?->text ?? self::ANONYMOUS;
                $found = [...$found, ...$this->declared($namespace, null, $name)];
            } else {
                $owner = array_last(array_filter($owners, static fn (?string $owner): bool => null !== $owner));

                foreach ($this->memberNamesAt($tokens, $at, $owner) as $name) {
                    $found = [...$found, ...$this->declared($namespace, $owner, $name)];
                }
            }
        }

        return $found;
    }

    // Parsed, so a keyword used as a method or constant name reads as a name; a file that does not parse gives no proof.
    /**
     * @return list<PhpToken>
     */
    private function significantTokensOf(string $code): array
    {
        try {
            $tokens = PhpToken::tokenize($code, TOKEN_PARSE);
        } catch (ParseError) {
            return [];
        }

        return array_values(array_filter($tokens, static fn (PhpToken $token): bool => !$token->isIgnorable()));
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function namespaceAfter(array $tokens, int $at): string
    {
        $next = $tokens[$at + 1] ?? null;

        return null !== $next && $next->is([T_STRING, T_NAME_QUALIFIED]) ? $next->text : '';
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function nameAfter(array $tokens, int $at): ?PhpToken
    {
        $next = $tokens[$at + 1] ?? null;

        return null !== $next && $next->is(T_STRING) ? $next : null;
    }

    /**
     * @return list<array{namespace: string, owner: ?string, name: string, line: int}>
     */
    private function declared(string $namespace, ?string $owner, ?PhpToken $name): array
    {
        return $name instanceof PhpToken ? [['namespace' => $namespace, 'owner' => $owner, 'name' => $name->text, 'line' => $name->line]] : [];
    }

    // An import of a function or a constant follows `use`, so it declares nothing.
    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<PhpToken>
     */
    private function memberNamesAt(array $tokens, int $at, ?string $owner): array
    {
        $token = $tokens[$at];

        if (($tokens[$at - 1] ?? null)?->is(T_USE)) {
            return [];
        }

        return match (true) {
            $token->is(T_FUNCTION) => $this->functionNameAfter($tokens, $at),
            $token->is(T_CONST) => $this->constantNamesAfter($tokens, $at),
            $token->is(T_CASE) && null !== $owner => $this->enumCaseAfter($tokens, $at),
            default => [],
        };
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<PhpToken>
     */
    private function functionNameAfter(array $tokens, int $at): array
    {
        $name = ($tokens[$at + 1] ?? null)?->is('&') ? $this->nameAfter($tokens, $at + 1) : $this->nameAfter($tokens, $at);

        return $name instanceof PhpToken ? [$name] : [];
    }

    // Every name directly before an equals sign up to the semicolon, because a typed constant names its type first and one statement may declare several.
    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<PhpToken>
     */
    private function constantNamesAfter(array $tokens, int $at): array
    {
        $names = [];

        for ($next = $at + 1; isset($tokens[$next + 1]) && !$tokens[$next]->is(';'); ++$next) {
            if ($tokens[$next]->is(T_STRING) && $tokens[$next + 1]->is('=')) {
                $names[] = $tokens[$next];
            }
        }

        return $names;
    }

    // A case of a switch ends with a colon, an enum case with a semicolon or its value.
    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<PhpToken>
     */
    private function enumCaseAfter(array $tokens, int $at): array
    {
        $name = $this->nameAfter($tokens, $at);

        return $name instanceof PhpToken && ($tokens[$at + 2] ?? null)?->is([';', '=']) ? [$name] : [];
    }
}
