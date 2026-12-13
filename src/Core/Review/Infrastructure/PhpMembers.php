<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The methods and constants one level inside a class-like body, so a closure or an anonymous class in a method adds none; excluded, because it is built per file, not by the container.
#[Exclude]
final readonly class PhpMembers
{
    /**
     * @return list<PhpDeclaration>
     */
    public static function in(PhpTokens $tokens, string $owner, int $open): array
    {
        $end = $tokens->endOfGroup($open);
        $members = [];
        $depth = 0;

        for ($i = $open; $i < $end; ++$i) {
            $depth += $tokens->depthChange($i);

            if (1 === $depth) {
                array_push($members, ...self::memberAt($tokens, $owner, $i));
            }
        }

        return $members;
    }

    /**
     * @return list<PhpDeclaration>
     */
    private static function memberAt(PhpTokens $tokens, string $owner, int $index): array
    {
        $method = $tokens->is($index, T_FUNCTION) ? $tokens->functionNameAt($index) : null;

        return match (true) {
            null !== $method => [new PhpDeclaration(PhpDeclaration::METHOD_KIND, $owner, $method, true)],
            $tokens->is($index, T_CONST) => array_map(
                static fn (string $name): PhpDeclaration => new PhpDeclaration(PhpDeclaration::CONSTANT_KIND, $owner, $name, true),
                $tokens->constantNames($index, $tokens->endOfStatement($index)),
            ),
            default => [],
        };
    }
}
