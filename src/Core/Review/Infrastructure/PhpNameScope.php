<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Turns a name as a finding spells it into the fully qualified names it can mean in the file the finding cites; excluded, because it is built per search, not by the container; only the tests build it until the declaration scan gives a file's scope (issue #5024, part 2 of #4851).
#[Exclude]
final readonly class PhpNameScope
{
    private const string RELATIVE = '/^namespace\\\\(.+)$/i';
    private const string CONSTANT_KIND = 'constant';

    // $imports is null when the scope is unknown, because then only a fully qualified name can be resolved.
    private function __construct(
        private string $namespace,
        private ?PhpImports $imports,
    ) {
    }

    public static function of(string $namespace, PhpImports $imports): self
    {
        return new self($namespace, $imports);
    }

    // Because a cited file that is missing, no PHP file or has no single scope (two namespaces, an import below code, no parse) gives a relative name no meaning.
    public static function unknown(): self
    {
        return new self('', null);
    }

    // In the order PHP tries them, because a plain function or constant falls back to the global name; null for a relative name in an unknown scope, since it may mean anything.
    /**
     * @return list<string>|null
     */
    public function qualify(SoughtName $sought): ?array
    {
        if (str_starts_with($sought->classLike, '\\')) {
            return [substr($sought->classLike, 1)];
        }

        if (!$this->imports instanceof PhpImports) {
            return null;
        }

        // No import and no global fallback for `namespace\Cart`, because the operator names the current namespace itself.
        if (1 === preg_match(self::RELATIVE, $sought->classLike, $relative)) {
            return [$this->qualified($relative[1])];
        }

        return $sought->isStandalone() ? $this->standalone($sought, $this->imports) : [$this->classLike($sought->classLike, $this->imports)];
    }

    private function qualified(string $name): string
    {
        return '' === $this->namespace ? $name : $this->namespace.'\\'.$name;
    }

    // A qualified function or constant name starts with a namespace alias, so it resolves like a class name; a plain one may fall back to the global name.
    /**
     * @return list<string>
     */
    private function standalone(SoughtName $sought, PhpImports $imports): array
    {
        if (str_contains($sought->classLike, '\\')) {
            return [$this->classLike($sought->classLike, $imports)];
        }

        $type = self::CONSTANT_KIND === $sought->kind ? PhpImports::CONSTANT_TYPE : PhpImports::FUNCTION_TYPE;
        $imported = $imports->nameFor($type, $sought->classLike);

        if (null !== $imported) {
            return [$imported];
        }

        $local = $this->qualified($sought->classLike);

        return $local === $sought->classLike ? [$local] : [$local, $sought->classLike];
    }

    private function classLike(string $name, PhpImports $imports): string
    {
        $cut = strpos($name, '\\');
        $first = false === $cut ? $name : substr($name, 0, $cut);
        $imported = $imports->nameFor(PhpImports::CLASS_TYPE, $first);

        if (null !== $imported) {
            return $imported.(false === $cut ? '' : substr($name, $cut));
        }

        return $this->qualified($name);
    }
}
