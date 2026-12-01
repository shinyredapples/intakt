<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PHPStan\BetterReflection\Reflection\Adapter\ReflectionClass;
use PHPStan\PhpDoc\ResolvedPhpDocBlock;
use PHPStan\Type\FileTypeMapper;

// because PHPStan drops the PHPDoc of a trait method under a name an alias took it from, the PHPDoc is read here under each name PHPStan may keep it, in the class that uses the trait, which puts its `@use` arguments and constants in place
final readonly class TraitPhpDoc
{
    public function __construct(private FileTypeMapper $typeMapper)
    {
    }

    // read in the trait's own file otherwise, because PHPStan finds a trait only when the `use` line spells its name exactly as declared
    public function of(TraitMethodOrigin $origin, string $comment): ?ResolvedPhpDocBlock
    {
        if ('' === $comment || !$origin->user instanceof ReflectionClass) {
            return null;
        }

        $user = $origin->user;
        $inUser = array_map(fn (string $name): ResolvedPhpDocBlock => $this->typeMapper->getResolvedPhpDoc((string) $user->getFileName(), $user->getName(), $origin->declaringName(), $name, $comment), $origin->documentedAs);

        return array_find($inUser, static fn (ResolvedPhpDocBlock $doc): bool => $doc->hasPhpDocString()) ?? $this->typeMapper->getResolvedPhpDoc($origin->declaringFile(), $origin->declaringName(), null, $origin->documentedAs[0], $comment);
    }
}
