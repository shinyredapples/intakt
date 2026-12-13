<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One declaration token found in a PHP file; excluded, because it is built per scan, not by the container; only the tests build it until the verdict step uses the lookup (issue #4848).
#[Exclude]
final readonly class PhpDeclaration
{
    public const string CLASS_KIND = 'class';
    public const string INTERFACE_KIND = 'interface';
    public const string TRAIT_KIND = 'trait';
    public const string ENUM_KIND = 'enum';
    public const string FUNCTION_KIND = 'function';
    public const string CONSTANT_KIND = 'constant';
    public const string METHOD_KIND = 'method';
    public const array CLASS_LIKE_KINDS = [self::CLASS_KIND, self::INTERFACE_KIND, self::TRAIT_KIND, self::ENUM_KIND];

    // $certain is false for a declaration after top-level code or inside a block, because whether it runs is not known without running the file.
    public function __construct(
        public string $kind,
        public string $name,
        public ?string $member,
        public bool $certain,
    ) {
    }

    public static function qualify(string $namespace, string $name): string
    {
        return '' === $namespace ? $name : $namespace.'\\'.$name;
    }

    public function isClassLike(): bool
    {
        return in_array($this->kind, self::CLASS_LIKE_KINDS, true);
    }

    // Class-likes, functions and methods compare without letter case, as PHP does; a constant keeps the case of its own name, but not of its namespace.
    public function isNamed(string $qualified): bool
    {
        if (self::CONSTANT_KIND !== $this->kind || null !== $this->member) {
            return 0 === strcasecmp($this->name, $qualified);
        }

        return $this->namespaceOf($this->name) === $this->namespaceOf($qualified) && self::lastPartOf($this->name) === self::lastPartOf($qualified);
    }

    public static function lastPartOf(string $name): string
    {
        $cut = strrpos($name, '\\');

        return false === $cut ? $name : substr($name, $cut + 1);
    }

    private function namespaceOf(string $name): string
    {
        $cut = strrpos($name, '\\');

        return strtolower(false === $cut ? '' : substr($name, 0, $cut));
    }
}
