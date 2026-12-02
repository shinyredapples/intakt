<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Modifiers;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionClass;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionMethod;

// One name of a class or trait and the declaration PHP gives it, followed through the `use` blocks; user is the class whose `use` block brings the method, and documentedAs lists the names PHPStan may keep the trait's PHPDoc under.
final readonly class TraitMethodOrigin
{
    /**
     * @param non-empty-list<string> $documentedAs
     */
    public function __construct(
        public string $name,
        public int $modifiers,
        public ReflectionMethod $declaration,
        public array $documentedAs,
        public ?ReflectionClass $user = null,
    ) {
    }

    public function isPublic(): bool
    {
        return 0 !== ($this->modifiers & Modifiers::PUBLIC);
    }

    public function isAbstract(): bool
    {
        return 0 !== ($this->modifiers & Modifiers::ABSTRACT);
    }

    // because an alias or a modifier without a visibility keeps the one the trait gives
    public function under(string $name, int $visibility): self
    {
        $visible = 0 === $visibility ? $this->modifiers & Modifiers::VISIBILITY_MASK : $visibility;

        return clone($this, ['name' => $name, 'modifiers' => $visible | ($this->modifiers & Modifiers::ABSTRACT)]);
    }

    // because PHPStan keeps the PHPDoc of a method an alias renames under the alias, and only the `use` line that names the declaring trait renames it there
    /**
     * @param list<string> $aliases
     */
    public function documentedUnder(array $aliases): self
    {
        return clone($this, ['documentedAs' => [...$this->documentedAs, ...$aliases]]);
    }

    public function usedBy(ReflectionClass $user): self
    {
        return clone($this, ['user' => $user]);
    }

    public function isDeclaredIn(ReflectionClass $class): bool
    {
        return $this->declaringName() === $class->getName();
    }

    // the reflection names the class that takes a trait method as its declaring class, so the trait is read from what it reflects
    public function declaringName(): string
    {
        return $this->declaration->getBetterReflection()->getDeclaringClass()->getName();
    }

    public function declaringFile(): ?string
    {
        return $this->declaration->getBetterReflection()->getDeclaringClass()->getFileName();
    }

    // by place, because the reflection keeps an alias under its own name only
    public function isDeclarationOf(ReflectionMethod $method): bool
    {
        return $this->placeOf($method) === $this->placeOf($this->declaration);
    }

    /**
     * @return array{string, int, int}
     */
    private function placeOf(ReflectionMethod $method): array
    {
        $reflected = $method->getBetterReflection();

        return [$reflected->getDeclaringClass()->getName(), $reflected->getStartLine(), $reflected->getStartColumn()];
    }
}
