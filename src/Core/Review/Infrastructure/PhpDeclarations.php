<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use ParseError;
use PhpToken;

// The names a PHP file declares, read from PHP's own tokens and never by loading the code, so a call, an import, a comment or a string never counts as a declaration.
/**
 * @phpstan-type Scope array{namespace: string, owners: list<?string>, pending: ?string, halted: bool, alternative: bool}
 * @phpstan-type Declaration array{namespace: string, owner: ?string, name: string, kind: string, line: int, conditional: bool}
 */
final readonly class PhpDeclarations
{
    // A class-like by its own keyword, so a finding that names one kind is refuted only by a declaration of that kind.
    public const array CLASS_LIKE_KINDS = ['class', 'interface', 'trait', 'enum'];
    public const string FUNCTION_KIND = 'function';
    public const string CONSTANT_KIND = 'constant';
    public const string CASE_KIND = 'case';
    private const array CLASS_LIKE = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];
    private const array OPENING_BRACES = ['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
    // Statements after which the rest of the file may never run, so a declaration below one is not certain.
    private const array LEAVING = [T_RETURN, T_EXIT, T_THROW, T_HALT_COMPILER];
    // Ends of blocks written with a colon, because such a block has no braces to tell which declarations sit inside it, and a goto, because it may jump over any line of the file.
    private const array UNSTRUCTURED = [T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE, T_GOTO];
    // An owner no sought name can carry, so a member of an anonymous class is never found.
    private const string ANONYMOUS = '';
    // Marks a braced namespace's brace, because it opens no class-like and makes nothing inside it conditional; a backslash, because no class can carry it as its name.
    private const string NAMESPACE_BLOCK = '\\';

    // Each declaration says whether it is conditional: inside a function, a branch or a loop, below a statement that may leave the file, or in a file with colon blocks or a goto, because the file may run without declaring it.
    /**
     * @return list<Declaration>
     */
    public function in(string $code): array
    {
        $tokens = $this->significantTokensOf($code);
        $alternative = [] !== array_filter($tokens, static fn (PhpToken $token): bool => $token->is(self::UNSTRUCTURED));
        $scope = ['namespace' => '', 'owners' => [], 'pending' => null, 'halted' => false, 'alternative' => $alternative];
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
     * @param list<PhpToken> $tokens
     * @param Scope          $scope
     *
     * @return array{Scope, list<Declaration>}
     */
    private function readAt(array $tokens, int $at, array $scope): array
    {
        $token = $tokens[$at];

        return match (true) {
            $token->is(T_NAMESPACE) => [$this->namespaceAt($tokens, $at, $scope), []],
            $token->is(self::OPENING_BRACES) => [$this->opened($scope, $token), []],
            $token->is('}') => [['owners' => array_slice($scope['owners'], 0, -1)] + $scope, []],
            $token->is(self::LEAVING) => [['halted' => $scope['halted'] || !$this->isConditional($scope['owners'])] + $scope, []],
            $token->is(self::CLASS_LIKE) && !$this->isAt($tokens, $at - 1, T_DOUBLE_COLON) => $this->classLikeAt($tokens, $at, $scope),
            default => [$scope, $this->membersAt($tokens, $at, $scope)],
        };
    }

    /**
     * @param list<PhpToken> $tokens
     * @param Scope          $scope
     *
     * @return Scope
     */
    private function namespaceAt(array $tokens, int $at, array $scope): array
    {
        $named = $this->isAt($tokens, $at + 1, [T_STRING, T_NAME_QUALIFIED]);
        $braced = $this->isAt($tokens, $named ? $at + 2 : $at + 1, '{');

        return ['namespace' => $named ? $tokens[$at + 1]->text : '', 'pending' => $braced ? self::NAMESPACE_BLOCK : null] + $scope;
    }

    // Only the brace that opens a class-like body or a namespace names its owner, because a method's body or a string's interpolation belongs to the class around it.
    /**
     * @param Scope $scope
     *
     * @return Scope
     */
    private function opened(array $scope, PhpToken $brace): array
    {
        if (!$brace->is('{')) {
            return ['owners' => [...$scope['owners'], null]] + $scope;
        }

        return ['owners' => [...$scope['owners'], $scope['pending']], 'pending' => null] + $scope;
    }

    // Any open brace other than a namespace's, because a declaration inside a function, a branch or a loop may never run.
    /**
     * @param list<?string> $owners
     */
    private function isConditional(array $owners): bool
    {
        return [] !== array_filter($owners, static fn (?string $owner): bool => self::NAMESPACE_BLOCK !== $owner);
    }

    /**
     * @param list<PhpToken>              $tokens
     * @param int|string|list<int|string> $kind
     */
    private function isAt(array $tokens, int $at, int|string|array $kind): bool
    {
        return isset($tokens[$at]) && $tokens[$at]->is($kind);
    }

    /**
     * @param list<PhpToken> $tokens
     * @param Scope          $scope
     *
     * @return array{Scope, list<Declaration>}
     */
    private function classLikeAt(array $tokens, int $at, array $scope): array
    {
        $name = $this->nameAfter($tokens, $at);
        $pending = $name instanceof PhpToken ? $name->text : self::ANONYMOUS;
        $place = ['namespace' => $scope['namespace'], 'owner' => null, 'conditional' => $scope['halted'] || $scope['alternative'] || $this->isConditional($scope['owners'])];

        return [['pending' => $pending] + $scope, $this->declared(strtolower($tokens[$at]->text), $place, $name)];
    }

    // A member only directly in a class-like body, so a function declared inside a method is no member, and conditional when its class-like is.
    /**
     * @param list<PhpToken> $tokens
     * @param Scope          $scope
     *
     * @return list<Declaration>
     */
    private function membersAt(array $tokens, int $at, array $scope): array
    {
        $direct = [] === $scope['owners'] ? null : array_last($scope['owners']);
        $owner = self::NAMESPACE_BLOCK === $direct ? null : $direct;
        $enclosing = null === $owner ? $scope['owners'] : array_slice($scope['owners'], 0, -1);
        $place = ['namespace' => $scope['namespace'], 'owner' => $owner, 'conditional' => $scope['halted'] || $scope['alternative'] || $this->isConditional($enclosing)];

        [$kind, $names] = $this->memberNamesAt($tokens, $at, $owner);

        return array_merge([], ...array_map(fn (PhpToken $name): array => $this->declared($kind, $place, $name), $names));
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function nameAfter(array $tokens, int $at): ?PhpToken
    {
        return $this->isAt($tokens, $at + 1, T_STRING) ? $tokens[$at + 1] : null;
    }

    // The place is one array, because the namespace, the class-like and whether it may not run together say where a name is declared, null as owner outside a class-like.
    /**
     * @param array{namespace: string, owner: ?string, conditional: bool} $place
     *
     * @return list<Declaration>
     */
    private function declared(string $kind, array $place, ?PhpToken $name): array
    {
        return $name instanceof PhpToken ? [['namespace' => $place['namespace'], 'owner' => $place['owner'], 'name' => $name->text, 'kind' => $kind, 'line' => $name->line, 'conditional' => $place['conditional']]] : [];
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

    // Only a function with a body that does something, because an interface's or an abstract method's signature, an empty body or one that starts by throwing does not implement it.
    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<PhpToken>
     */
    private function functionNameAfter(array $tokens, int $at): array
    {
        $name = $this->isAt($tokens, $at + 1, '&') ? $this->nameAfter($tokens, $at + 1) : $this->nameAfter($tokens, $at);
        $end = $this->signatureEndAfter($tokens, $at);
        $doesSomething = $this->isAt($tokens, $end, '{') && !$this->isAt($tokens, $end + 1, ['}', T_THROW]);

        return $name instanceof PhpToken && $doesSomething ? [$name] : [];
    }

    // The first brace or semicolon outside the parameter list, because a parameter's default may hold a closure with a body of its own; past the last token when there is none.
    /**
     * @param list<PhpToken> $tokens
     */
    private function signatureEndAfter(array $tokens, int $at): int
    {
        $depth = 0;

        for ($next = $at + 1; isset($tokens[$next]); ++$next) {
            $depth += match (true) {
                $tokens[$next]->is('(') => 1,
                $tokens[$next]->is(')') => -1,
                default => 0,
            };

            if (0 === $depth && $tokens[$next]->is(['{', ';'])) {
                return $next;
            }
        }

        return count($tokens);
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
