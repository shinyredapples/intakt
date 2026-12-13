<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The declarations no prelude makes certain: those after the first top-level statement that is no declaration, and those nested in a function or class-like body. Every one is found, none is certain. Methods, class constants and trait imports one level inside a class-like body are members, not declarations of their own. Excluded, because it is built per file, not by the container.
#[Exclude]
final class PhpLooseScan
{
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

    public static function within(PhpTokens $tokens, string $namespace): self
    {
        return new self($tokens, $namespace);
    }

    // Scanned for a certain statement's attributes, parameter defaults, body or constant value too, because a closure there may declare a function of its own.
    /**
     * @return list<PhpDeclaration>
     */
    public function declarationsIn(int $from, int $end): array
    {
        $this->code($from, $end);

        return $this->declarations;
    }

    /**
     * @return list<PhpDeclaration>
     */
    public static function inClassLikeBody(PhpTokens $tokens, int $open, string $namespace): array
    {
        $scan = new self($tokens, $namespace);
        $scan->classLikeBody($open + 1, $tokens->endOfGroup($open) - 1);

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
            $this->isClassLikeKeyword($i) => $this->classLikeAt($i),
            null !== $function => $this->found(PhpDeclaration::FUNCTION_KIND, $function, $i),
            $this->tokens->is($i, T_CONST) => $this->constantsAt($i),
            default => $i + 1,
        };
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

    // Only before a name or after `new`, because elsewhere the word is `Cart::class`, a member called `class` or a named argument such as `class: 1`.
    private function isClassLikeKeyword(int $i): bool
    {
        return $this->tokens->is($i, PhpTokens::CLASS_LIKES)
            && !$this->tokens->is($i - 1, self::MEMBER_ACCESS)
            && ($this->tokens->is($i - 1, T_NEW) || $this->tokens->isName($i + 1));
    }

    // An anonymous class adds no name, but its body is scanned all the same, so its methods are not taken for functions.
    private function classLikeAt(int $i): int
    {
        if (!$this->tokens->is($i - 1, T_NEW)) {
            $this->found(strtolower($this->tokens->text($i)), $this->tokens->text($i + 1), $i);
        }

        $open = $this->tokens->indexOfNext(['{'], $this->afterArguments($i + 1));

        if (null === $open) {
            return $i + 1;
        }

        $end = $this->tokens->endOfGroup($open);
        $this->classLikeBody($open + 1, $end - 1);

        return $end;
    }

    // The arguments of an anonymous class are code, because a closure among them may declare a function.
    private function afterArguments(int $i): int
    {
        if (!$this->tokens->is($i, '(')) {
            return $i;
        }

        $end = $this->tokens->endOfGroup($i);
        $this->code($i + 1, $end - 1);

        return $end;
    }

    private function found(string $kind, string $name, int $i): int
    {
        $this->declarations[] = new PhpDeclaration($kind, PhpDeclaration::qualify($this->namespace, $name), null, false);

        return $i + 1;
    }

    private function classLikeBody(int $from, int $end): void
    {
        $depth = 0;
        $i = $from;

        while ($i < $end) {
            $next = 0 === $depth ? $this->afterMemberToken($i) : $this->afterCodeToken($i);
            $depth += $next === $i + 1 ? $this->tokens->depthChange($i) : 0;
            $i = $next;
        }
    }

    // One level inside a class-like body, constant names, trait imports and method names are skipped, because they belong to the class-like; a constant's value, a closure and anything deeper, as in a method body or a property hook, is code.
    private function afterMemberToken(int $i): int
    {
        return match (true) {
            $this->tokens->is($i, T_USE) => $this->endOfUse($i),
            $this->tokens->is($i, T_CONST) => $this->afterMemberConstant($i),
            $this->tokens->is($i, T_FUNCTION) && null !== $this->tokens->functionNameAt($i) => $i + 2,
            $this->isClassLikeKeyword($i) => $this->classLikeAt($i),
            default => $i + 1,
        };
    }

    private function afterMemberConstant(int $i): int
    {
        $end = $this->tokens->endOfStatement($i);
        $this->code($i + 1, $end);

        return $end + 1;
    }

    private function constantsAt(int $i): int
    {
        foreach ($this->tokens->constantNames($i, $this->tokens->endOfStatement($i)) as $name) {
            $this->found(PhpDeclaration::CONSTANT_KIND, $name, $i);
        }

        return $i + 1;
    }
}
