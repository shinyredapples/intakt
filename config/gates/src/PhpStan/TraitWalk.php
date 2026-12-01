<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ClassReflection;

// because one collected block may lead to several traits of one file, and to a cycle of traits that use each other, the walk keeps the route to the trait read now and parses and searches each file once
final class TraitWalk
{
    /** @var array<string, true> */
    private array $route;

    /** @var array<string, array<string, list<Trait_>>> */
    private array $declarations = [];

    public function __construct(private readonly Parser $parser, string $start)
    {
        $this->route = [$start => true];
    }

    public function isOnRoute(string $trait): bool
    {
        return isset($this->route[$trait]);
    }

    public function enter(string $trait): void
    {
        $this->route[$trait] = true;
    }

    public function leave(string $trait): void
    {
        unset($this->route[$trait]);
    }

    // because several traits may start on one line, the declaration is matched by its name too, and every declaration of that name on that line is read, as PHPStan reads them for an analyzed wrapper, so a wrapper declared in both branches of a condition is composed from both (intakt.traitDeclaredOnce refuses such a file on a full run)
    /**
     * @return list<Trait_>
     */
    public function declarationsOf(ClassReflection $trait): array
    {
        $file = $trait->getFileName();

        if (null === $file) {
            return [];
        }

        $this->declarations[$file] ??= $this->indexed($file);

        return $this->declarations[$file][$trait->getNativeReflection()->getStartLine().':'.strtolower($trait->getName())] ?? [];
    }

    /**
     * @return array<string, list<Trait_>>
     */
    private function indexed(string $file): array
    {
        $index = [];

        foreach (new NodeFinder()->findInstanceOf($this->parser->parseFile($file), Trait_::class) as $declaration) {
            $index[$declaration->getStartLine().':'.strtolower((string) $declaration->namespacedName?->toString())][] = $declaration;
        }

        return $index;
    }
}
