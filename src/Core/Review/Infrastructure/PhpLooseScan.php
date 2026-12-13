<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The declarations no prelude makes certain: those after the first top-level statement that is no declaration, and those nested in a function or class-like body. Every one is found, none is certain. Methods, class constants and trait imports one level inside a class-like body are members, not declarations of their own. Excluded, because it is built per file, not by the container.
#[Exclude]
final class PhpLooseScan
{
    private const array CLASS_LIKES = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];
    private const array MEMBER_ACCESS = [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];

    /** @var list<PhpDeclaration> */
    public private(set) array $declarations = [];
    public private(set) int $namespaces = 0;
    public private(set) bool $lateImport = false;

    private function __construct(private readonly PhpTokens $tokens, public private(set) string $namespace)
    {
    }

    public static function of(PhpTokens $tokens, int $from, string $namespace): self
    {
        $scan = new self($tokens, $namespace);
        $scan->code($from, $tokens->count());

        return $scan;
    }

    // The body opens at $open, a function's or a class-like's as $classLike says.
    /**
     * @return list<PhpDeclaration>
     */
    public static function nestedIn(PhpTokens $tokens, int $open, string $namespace, bool $classLike): array
    {
        $scan = new self($tokens, $namespace);
        $end = $tokens->endOfGroup($open) - 1;
        $classLike ? $scan->classLikeBody($open + 1, $end) : $scan->code($open + 1, $end);

        return $scan->declarations;
    }

    private function code(int $from, int $end): void
    {
        $i = $from;

        while ($i < $end) {
            $i = $this->afterCodeToken($i);
        }
    }

    private function afterCodeToken(int $i): int
    {
        $function = $this->tokens->is($i, T_FUNCTION) ? $this->tokens->functionNameAt($i) : null;

        return match (true) {
            $this->tokens->is($i, T_NAMESPACE) && $this->tokens->is($i + 1, [T_STRING, T_NAME_QUALIFIED, '{', ';']) => $this->namespaceAt($i),
            $this->tokens->is($i, T_USE) && !$this->tokens->is($i - 1, ')') => $this->lateImportAt($i),
            $this->tokens->is($i, self::CLASS_LIKES) && !$this->tokens->is($i - 1, self::MEMBER_ACCESS) => $this->classLikeAt($i),
            null !== $function => $this->found(PhpDeclaration::FUNCTION_KIND, $function, $i),
            $this->tokens->is($i, T_CONST) => $this->constantsAt($i),
            default => $i + 1,
        };
    }

    // Members one level deep are skipped; anything deeper, as in a method body or a property hook, is code.
    private function classLikeBody(int $from, int $end): void
    {
        $depth = 0;
        $i = $from;

        while ($i < $end) {
            $next = match (true) {
                0 === $depth && $this->tokens->is($i, [T_CONST, T_USE]) => $this->endOfUse($i),
                0 === $depth && $this->tokens->is($i, T_FUNCTION) => $i + 2,
                0 === $depth => $this->tokens->is($i, self::CLASS_LIKES) && !$this->tokens->is($i - 1, self::MEMBER_ACCESS) ? $this->classLikeAt($i) : $i + 1,
                default => $this->afterCodeToken($i),
            };
            $depth += $next === $i + 1 ? $this->tokens->depthChange($i) : 0;
            $i = $next;
        }
    }

    private function namespaceAt(int $i): int
    {
        $this->namespace = $this->tokens->nameAt($i + 1);
        ++$this->namespaces;

        return $i + 1;
    }

    private function lateImportAt(int $i): int
    {
        $this->lateImport = true;

        return $this->endOfUse($i);
    }

    // Past the `;` or the closing brace, because a group import and a trait import with adaptations end in a brace.
    private function endOfUse(int $i): int
    {
        $stop = $this->tokens->indexOfNext([';', '{'], $i) ?? $this->tokens->count();

        return $this->tokens->is($stop, '{') ? $this->tokens->endOfGroup($stop) : $stop + 1;
    }

    // An anonymous class adds no name, but its body is scanned all the same, so its methods are not taken for functions.
    private function classLikeAt(int $i): int
    {
        $named = !$this->tokens->is($i - 1, T_NEW) && $this->tokens->isName($i + 1);

        if ($named) {
            $this->found(strtolower($this->tokens->text($i)), $this->tokens->text($i + 1), $i);
        }

        $from = $this->tokens->is($i + 1, '(') ? $this->tokens->endOfGroup($i + 1) : $i + 1;
        $open = $this->tokens->indexOfNext(['{'], $from);

        if (null === $open) {
            return $i + 1;
        }

        $end = $this->tokens->endOfGroup($open);
        $this->classLikeBody($open + 1, $end - 1);

        return $end;
    }

    private function constantsAt(int $i): int
    {
        foreach ($this->tokens->constantNames($i, $this->tokens->endOfStatement($i)) as $name) {
            $this->found(PhpDeclaration::CONSTANT_KIND, $name, $i);
        }

        return $i + 1;
    }

    private function found(string $kind, string $name, int $i): int
    {
        $this->declarations[] = new PhpDeclaration($kind, PhpDeclaration::qualify($this->namespace, $name), null, false);

        return $i + 1;
    }
}
