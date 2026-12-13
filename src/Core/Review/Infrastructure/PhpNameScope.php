<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Turns a name as a finding spells it into the fully qualified names it can mean in the file the finding cites; excluded, because it is built per search, not by the container.
#[Exclude]
final readonly class PhpNameScope
{
    private function __construct(private ?PhpDeclarations $citedFile)
    {
    }

    // Null for a cited file that is missing or no PHP file, which leaves only a fully qualified name resolvable.
    public static function of(?PhpDeclarations $citedFile): self
    {
        return new self($citedFile);
    }

    /**
     * @return list<string>|null the names in the order PHP tries them, null when the file's scope is uncertain (two namespaces, an import below code)
     */
    public function qualify(SoughtName $sought): ?array
    {
        if (str_starts_with($sought->classLike, '\\')) {
            return [substr($sought->classLike, 1)];
        }

        if (!$this->citedFile instanceof PhpDeclarations || !$this->citedFile->hasOneScope()) {
            return null;
        }

        return $sought->isStandalone() ? $this->standalone($sought) : [$this->classLike($sought->classLike)];
    }

    // A qualified function or constant name starts with a namespace alias, so it resolves like a class name; a plain one may fall back to the global name.
    /**
     * @return list<string>
     */
    private function standalone(SoughtName $sought): array
    {
        $type = PhpDeclaration::CONSTANT_KIND === $sought->kind ? 'const' : 'function';

        if (str_contains($sought->classLike, '\\')) {
            return [$this->classLike($sought->classLike)];
        }

        $imported = $this->citedFile?->importedAs($type, $sought->classLike);

        if (null !== $imported) {
            return [$imported];
        }

        $local = $this->qualified($sought->classLike);

        return $local === $sought->classLike ? [$local] : [$local, $sought->classLike];
    }

    private function classLike(string $name): string
    {
        $cut = strpos($name, '\\');
        $first = false === $cut ? $name : substr($name, 0, $cut);
        $imported = $this->citedFile?->importedAs('class', $first);

        if (null !== $imported) {
            return $imported.(false === $cut ? '' : substr($name, $cut));
        }

        return $this->qualified($name);
    }

    private function qualified(string $name): string
    {
        $namespace = $this->citedFile?->namespace() ?? '';

        return '' === $namespace ? $name : $namespace.'\\'.$name;
    }
}
