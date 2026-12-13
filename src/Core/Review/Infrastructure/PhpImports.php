<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The `use` imports of one namespace of a PHP file, by kind; excluded, because it is built per file, not by the container; only the tests build it until the declaration scan reads a file's imports (issue #5024, part 2 of #4851).
#[Exclude]
final readonly class PhpImports
{
    public const string CLASS_TYPE = 'class';
    public const string FUNCTION_TYPE = 'function';
    public const string CONSTANT_TYPE = 'const';

    /**
     * @param array<string, array<string, string>> $names
     */
    private function __construct(private array $names)
    {
    }

    public static function none(): self
    {
        return new self([]);
    }

    // Takes the text between `use` and `;` because that is all an import statement holds: `A\B as C, D\E` or the group form `A\{B, function f}`. Comments are blanked first, because PHP reads `A /* c */ as B` as `A as B`; a line comment ends at a CR or an LF, as in PHP. Only the separator before a group's brace stands alone among the tokens, so only its spaces are dropped; the space between `function` and `\D\f` stays a boundary.
    public function with(string $statement): self
    {
        $names = $this->names;
        $plain = preg_replace('~/\*.*?\*/|(?://|#)[^\r\n]*~s', ' ', $statement) ?? '';

        foreach ($this->entriesOf(preg_replace('/\s*\\\\\s*\{/', '\\{', $plain) ?? '') as [$type, $alias, $name]) {
            $names[$type][$this->keyOf($type, $alias)] = $name;
        }

        return new self($names);
    }

    public function nameFor(string $type, string $alias): ?string
    {
        return $this->names[$type][$this->keyOf($type, $alias)] ?? null;
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function entriesOf(string $statement): array
    {
        [$items, $prefix, $groupType] = $this->partsOf($statement);

        return array_values(array_filter(
            array_map(fn (string $item): ?array => $this->entryOf(trim($item), $prefix, $groupType), explode(',', $items)),
            static fn (?array $entry): bool => null !== $entry,
        ));
    }

    // Because a group import shares its prefix and may share its type, as in `use function A\{b, c}`.
    /**
     * @return array{string, string, string}
     */
    private function partsOf(string $statement): array
    {
        if (1 !== preg_match('/^(?:(?<type>function|const)\s+)?(?<prefix>[^{]*)\{(?<items>.*)\}$/is', trim($statement), $parts)) {
            // Because PHP gives a plain list's leading type word to every item, as in `use function A\a, A\b`.
            if (1 === preg_match('/^(?<type>function|const)\s+(?<items>.*)$/is', trim($statement), $list)) {
                return [$list['items'], '', strtolower($list['type'])];
            }

            return [$statement, '', ''];
        }

        return [$parts['items'], trim($parts['prefix']), strtolower($parts['type'])];
    }

    // Null for the empty item a group's trailing comma leaves, because it imports nothing.
    /**
     * @return array{string, string, string}|null
     */
    private function entryOf(string $item, string $prefix, string $groupType): ?array
    {
        // Without letter case and with any spacing, because PHP reads `USE FUNCTION A\b\n  AS c` as it reads the plain lower-case form.
        if (1 !== preg_match('/^(?:(?<type>function|const)\s+)?(?<name>\S+)(?:\s+as\s+(?<alias>\S+))?$/i', $item, $parts)) {
            return null;
        }

        $type = strtolower($parts['type']);
        $name = ltrim($prefix.$parts['name'], '\\');

        return [$this->typeOf('' !== $type ? $type : $groupType), $parts['alias'] ?? $this->lastPartOf($name), $name];
    }

    private function typeOf(string $word): string
    {
        return '' === $word ? self::CLASS_TYPE : $word;
    }

    private function lastPartOf(string $name): string
    {
        $cut = strrpos($name, '\\');

        return false === $cut ? $name : substr($name, $cut + 1);
    }

    // A class or function alias is kept in lower case, because PHP compares them without letter case.
    private function keyOf(string $type, string $alias): string
    {
        return self::CONSTANT_TYPE === $type ? $alias : strtolower($alias);
    }
}
