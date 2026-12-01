<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PHPStan\BetterReflection\Reflection\Adapter\ReflectionClass;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionMethod;
use PHPStan\BetterReflection\Reflection\Adapter\ReflectionProperty;
use PHPStan\Reflection\ClassReflection;

final readonly class ContractBoundary
{
    private const string CONTRACT_FOLDER = '~^src/[^/]+/[^/]+/Contract/~';

    public function __construct(private string $root)
    {
    }

    public function isContract(string $file): bool
    {
        return str_starts_with($file, $this->root.'/') && 1 === preg_match(self::CONTRACT_FOLDER, substr($file, strlen($this->root) + 1));
    }

    public function isOfThisProject(?string $file): bool
    {
        return is_string($file) && str_starts_with($file, $this->root.'/src/');
    }

    // the reflection names the class that takes a trait's member as its declaring class, so the trait is read from what it reflects
    public function isOfVendorTrait(ReflectionMethod|ReflectionProperty|null $member): bool
    {
        $declaring = $member?->getBetterReflection()->getDeclaringClass();

        return true === $declaring?->isTrait() && !$this->isOfThisProject($declaring->getFileName());
    }

    // a member PHP or a vendor package declares has a signature this project cannot change, and a member of a parent under Contract/ is judged in the parent's own file
    public function isJudgedIn(ClassReflection $class, ReflectionClass $declaring): bool
    {
        $file = (string) $declaring->getFileName();

        return $declaring->getName() === $class->getName() || ($this->isOfThisProject($file) && !$this->isContract($file)) || $this->isSpecializedIn($class, $declaring);
    }

    // a member a generic parent under Contract/ declares is judged here too when this class fills the parent's templates through @extends or @implements, because those arguments give it a type of its own, which PHPStan reads with them in place
    private function isSpecializedIn(ClassReflection $class, ReflectionClass $declaring): bool
    {
        return $this->isContract((string) $declaring->getFileName()) && true === $class->getAncestorWithClassName($declaring->getName())?->isGeneric();
    }
}
