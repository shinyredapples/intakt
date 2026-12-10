<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use ParseError;
use PhpToken;

// The names a PHP file declares, read from PHP's own tokens and never by loading the code, so a call, an import, a comment or a string never counts as a declaration.
final readonly class PhpDeclarations
{
    public const string CLASS_LIKE_KIND = 'class-like';
    public const string FUNCTION_KIND = 'function';
    private const string CONSTANT_KIND = 'constant';
    private const string CASE_KIND = 'case';
    private const array CLASS_LIKE = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];
    private const array OPENING_BRACES = ['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
    // An owner no sought name can carry, so a member of an anonymous class is never found.
    private const string ANONYMOUS = '';

    /**
     * @return list<array{namespace: string, owner: ?string, name: string, kind: string, line: int}>
     */
    public function in(string $code): array
    {
        $tokens = $this->significantTokensOf($code);
        $scope = ['namespace' => '', 'owners' => [], 'pending' => null];
        $found = [];

        foreach (array_keys($tokens) as $at) {
            [$scope, $declared] = $this->readAt($tokens, $at, $scope);
            $found = [...$found, ...$declared];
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

    // The owners stack holds one entry per open brace, so a closing brace of a method or a string's interpolation never ends the class around it.
    /**
     * @param list<PhpToken>                                                    $tokens
     * @param array{namespace: string, owners: list<?string>, pending: ?string} $scope
     *
     * @return array{array{namespace: string, owners: list<?string>, pending: ?string}, list<array{namespace: string, owner: ?string, name: string, kind: string, line: int}>}
     */
    private function readAt(array $tokens, int $at, array $scope): array
    {
        $token = $tokens[$at];

        return match (true) {
            $token->is(T_NAMESPACE) => [['namespace' => $this->namespaceAfter($tokens, $at)] + $scope, []],
            $token->is(self::OPENING_BRACES) => [$this->opened($scope, $token), []],
            $token->is('}') => [['owners' => array_slice($scope['owners'], 0, -1)] + $scope, []],
            $token->is(self::CLASS_LIKE) => $this->classLikeAt($tokens, $at, $scope),
            default => [$scope, $this->membersAt($tokens, $at, $scope)],
        };
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function namespaceAfter(array $tokens, int $at): string
    {
        return $this->isAt($tokens, $at + 1, [T_STRING, T_NAME_QUALIFIED]) ? $tokens[$at + 1]->text : '';
    }

    // Only the brace that opens a class-like body names an owner, because a method's body or a string's interpolation belongs to the class around it.
    /**
     * @param array{namespace: string, owners: list<?string>, pending: ?string} $scope
     *
     * @return array{namespace: string, owners: list<?string>, pending: ?string}
     */
    private function opened(array $scope, PhpToken $brace): array
    {
        if (!$brace->is('{')) {
            return ['owners' => [...$scope['owners'], null]] + $scope;
        }

        return ['namespace' => $scope['namespace'], 'owners' => [...$scope['owners'], $scope['pending']], 'pending' => null];
    }

    /**
     * @param list<PhpToken>                                                    $tokens
     * @param array{namespace: string, owners: list<?string>, pending: ?string} $scope
     *
     * @return array{array{namespace: string, owners: list<?string>, pending: ?string}, list<array{namespace: string, owner: ?string, name: string, kind: string, line: int}>}
     */
    private function classLikeAt(array $tokens, int $at, array $scope): array
    {
        $name = $this->nameAfter($tokens, $at);
        $pending = $name instanceof PhpToken ? $name->text : self::ANONYMOUS;

        return [['pending' => $pending] + $scope, $this->declared(self::CLASS_LIKE_KIND, ['namespace' => $scope['namespace'], 'owner' => null], $name)];
    }

    /**
     * @param list<PhpToken>                                                    $tokens
     * @param array{namespace: string, owners: list<?string>, pending: ?string} $scope
     *
     * @return list<array{namespace: string, owner: ?string, name: string, kind: string, line: int}>
     */
    private function membersAt(array $tokens, int $at, array $scope): array
    {
        $owner = array_last(array_filter($scope['owners'], static fn (?string $owner): bool => null !== $owner));

        [$kind, $names] = $this->memberNamesAt($tokens, $at, $owner);

        return array_merge([], ...array_map(fn (PhpToken $name): array => $this->declared($kind, ['namespace' => $scope['namespace'], 'owner' => $owner], $name), $names));
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function nameAfter(array $tokens, int $at): ?PhpToken
    {
        return $this->isAt($tokens, $at + 1, T_STRING) ? $tokens[$at + 1] : null;
    }

    /**
     * @param list<PhpToken>              $tokens
     * @param int|string|list<int|string> $kind
     */
    private function isAt(array $tokens, int $at, int|string|array $kind): bool
    {
        return isset($tokens[$at]) && $tokens[$at]->is($kind);
    }

    // The place is one array, because the namespace and the class-like together say where a name is declared, null as owner at the top of the namespace.
    /**
     * @param array{namespace: string, owner: ?string} $place
     *
     * @return list<array{namespace: string, owner: ?string, name: string, kind: string, line: int}>
     */
    private function declared(string $kind, array $place, ?PhpToken $name): array
    {
        return $name instanceof PhpToken ? [[...$place, 'name' => $name->text, 'kind' => $kind, 'line' => $name->line]] : [];
    }

    // An import of a function or a constant follows `use`, so it declares nothing.
    /**
     * @param list<PhpToken> $tokens
     *
     * @return array{string, list<PhpToken>}
     */
    private function memberNamesAt(array $tokens, int $at, ?string $owner): array
    {
        $token = $tokens[$at];

        if ($this->isAt($tokens, $at - 1, T_USE)) {
            return [self::CONSTANT_KIND, []];
        }

        return match (true) {
            $token->is(T_FUNCTION) => [self::FUNCTION_KIND, $this->functionNameAfter($tokens, $at)],
            $token->is(T_CONST) => [self::CONSTANT_KIND, $this->constantNamesAfter($tokens, $at)],
            $token->is(T_CASE) && null !== $owner => [self::CASE_KIND, $this->enumCaseAfter($tokens, $at)],
            default => [self::CONSTANT_KIND, []],
        };
    }

    // Only a function with a body, because an interface's or an abstract method's signature does not implement it.
    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<PhpToken>
     */
    private function functionNameAfter(array $tokens, int $at): array
    {
        $name = $this->isAt($tokens, $at + 1, '&') ? $this->nameAfter($tokens, $at + 1) : $this->nameAfter($tokens, $at);

        return $name instanceof PhpToken && $this->hasBodyAfter($tokens, $at) ? [$name] : [];
    }

    // The first brace or semicolon outside the parameter list, because a parameter's default may hold a closure with a body of its own.
    /**
     * @param list<PhpToken> $tokens
     */
    private function hasBodyAfter(array $tokens, int $at): bool
    {
        $depth = 0;

        for ($next = $at + 1; isset($tokens[$next]); ++$next) {
            $depth += match (true) {
                $tokens[$next]->is('(') => 1,
                $tokens[$next]->is(')') => -1,
                default => 0,
            };

            if (0 === $depth && $tokens[$next]->is(['{', ';'])) {
                return $tokens[$next]->is('{');
            }
        }

        return false;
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

    // Only a case followed by a semicolon or its value, because a case of a switch ends with a colon and declares nothing.
    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<PhpToken>
     */
    private function enumCaseAfter(array $tokens, int $at): array
    {
        $name = $this->nameAfter($tokens, $at);

        return $name instanceof PhpToken && $this->isAt($tokens, $at + 2, [';', '=']) ? [$name] : [];
    }
}
