<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Turns a name as a finding spells it into the fully qualified names it can mean in the file the finding cites; excluded, because it is built per search, not by the container.
#[Exclude]
final readonly class PhpNameScope
{
    private const string RELATIVE = '/^namespace\\\\(.+)$/i';

    private function __construct(private ?PhpDeclarations $citedFile)
    {
    }

    // The cited file is null when it is missing or no PHP file, because then only a fully qualified name can be resolved.
    public static function of(?PhpDeclarations $citedFile): self
    {
        return new self($citedFile);
    }

    // The names come in the order PHP tries them; null when the file's scope is uncertain, because it has two namespaces, an import below code or no parse.
    /**
     * @return list<string>|null
     */
    public function qualify(SoughtName $sought): ?array
    {
        if (str_starts_with($sought->classLike, '\\')) {
            return [substr($sought->classLike, 1)];
        }

        if (!$this->citedFile instanceof PhpDeclarations || !$this->citedFile->hasOneScope()) {
            return null;
        }

        // No import and no global fallback for `namespace\Cart`, because the operator names the current namespace itself.
        if (1 === preg_match(self::RELATIVE, $sought->classLike, $relative)) {
            return [$this->qualified($relative[1])];
        }

        return $sought->isStandalone() ? $this->standalone($sought) : [$this->classLike($sought->classLike)];
    }

    private function qualified(string $name): string
    {
        $namespace = $this->citedFile?->namespace() ?? '';

        return '' === $namespace ? $name : $namespace.'\\'.$name;
    }

    // A qualified function or constant name starts with a namespace alias, so it resolves like a class name; a plain one may fall back to the global name.
    /**
     * @return list<string>
     */
    private function standalone(SoughtName $sought): array
    {
        $type = PhpDeclaration::CONSTANT_KIND === $sought->kind ? PhpImports::CONSTANT_TYPE : PhpImports::FUNCTION_TYPE;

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
        $imported = $this->citedFile?->importedAs(PhpImports::CLASS_TYPE, $first);

        if (null !== $imported) {
            return $imported.(false === $cut ? '' : substr($name, $cut));
        }

        return $this->qualified($name);
    }
}
