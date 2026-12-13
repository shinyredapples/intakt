<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What follows the first top-level statement that is no declaration: every declaration token there is found, but none is certain, wherever it sits. Excluded, because it is built per file, not by the container.
#[Exclude]
final readonly class PhpLooseScan
{
    private const array CLASS_LIKES = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];
    private const array NOT_A_DECLARATION_AFTER = [T_DOUBLE_COLON, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];

    /**
     * @param list<PhpDeclaration> $declarations
     */
    private function __construct(
        public array $declarations,
        public string $namespace,
        public int $namespaces,
        public bool $lateImport,
    ) {
    }

    public static function of(PhpTokens $tokens, int $from, string $namespace): self
    {
        $declarations = [];
        $namespaces = 0;
        $lateImport = false;

        for ($i = $from; $i < $tokens->count(); ++$i) {
            if (self::namesNamespace($tokens, $i)) {
                $namespace = $tokens->nameAt($i + 1);
                ++$namespaces;
            }

            // Because any `use` that does not follow a closure's parameter list may be an import below code.
            $lateImport = $lateImport || ($tokens->is($i, T_USE) && !$tokens->is($i - 1, ')'));
            array_push($declarations, ...self::declarationsAt($tokens, $i, $namespace));
        }

        return new self($declarations, $namespace, $namespaces, $lateImport);
    }

    private static function namesNamespace(PhpTokens $tokens, int $index): bool
    {
        return $tokens->is($index, T_NAMESPACE) && $tokens->is($index + 1, [T_STRING, T_NAME_QUALIFIED, '{', ';']);
    }

    /**
     * @return list<PhpDeclaration>
     */
    private static function declarationsAt(PhpTokens $tokens, int $index, string $namespace): array
    {
        $function = $tokens->is($index, T_FUNCTION) ? $tokens->functionNameAt($index) : null;

        return match (true) {
            $tokens->is($index, self::CLASS_LIKES) && $tokens->isName($index + 1) && !$tokens->is($index - 1, self::NOT_A_DECLARATION_AFTER) => [
                new PhpDeclaration(strtolower($tokens->text($index)), PhpDeclaration::qualify($namespace, $tokens->text($index + 1)), null, false),
            ],
            null !== $function => [new PhpDeclaration(PhpDeclaration::FUNCTION_KIND, PhpDeclaration::qualify($namespace, $function), null, false)],
            $tokens->is($index, T_CONST) => array_map(
                static fn (string $name): PhpDeclaration => new PhpDeclaration(PhpDeclaration::CONSTANT_KIND, PhpDeclaration::qualify($namespace, $name), null, false),
                $tokens->constantNames($index, $tokens->endOfStatement($index)),
            ),
            default => [],
        };
    }
}
