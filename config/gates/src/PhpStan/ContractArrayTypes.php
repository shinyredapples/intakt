<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PHPStan\BetterReflection\Reflection\Adapter\ReflectionMethod;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\ConditionalType;
use PHPStan\Type\ConditionalTypeForParameter;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\UnionType;

final class ContractArrayTypes
{
    // the file of the trait a method keeps public under its own name, because a trait under Contract/ reports such a member itself; an alias is the class's own name, and so is a member @use fills
    public static function keptTraitFileOf(ReflectionMethod $method, ClassReflection $class): string
    {
        $origin = $method->getBetterReflection()->getDeclaringClass();
        $filled = $class->getAncestorWithClassName($origin->getName())?->getActiveTemplateTypeMap()->getTypes() ?? [];
        $kept = $origin->getName() !== $class->getName() && $origin->isTrait() && true === $origin->getMethod($method->getBetterReflection()->getName())?->isPublic() && !array_any($filled, static fn (Type $type): bool => !$type instanceof ErrorType);

        return $kept ? (string) $origin->getFileName() : '';
    }

    // a nullable or union type crosses the boundary in each of its members, and a conditional type in each of its branches, so each is judged on its own
    public static function isRefused(Type $type): bool
    {
        $branches = match (true) {
            $type instanceof UnionType => $type->getTypes(),
            $type instanceof ConditionalType, $type instanceof ConditionalTypeForParameter => [$type->getIf(), $type->getElse()],
            default => null,
        };

        if (null !== $branches) {
            return array_any($branches, self::isRefused(...));
        }

        return $type->isArray()->yes() && !self::isListOrStringMapOfObjects($type);
    }

    // the arguments a class passes through @extends, @implements or @use decide what a member its ancestor declares crosses the boundary as, so the ancestor's own templates are replaced by them, and no other template of the same name; a template left unresolved keeps its bound, which fails closed
    public static function specialized(Type $type, ClassReflection $class, string $declaring): Type
    {
        $ancestor = $declaring === $class->getName() ? null : $class->getAncestorWithClassName($declaring);

        if (!$ancestor instanceof ClassReflection) {
            return $type;
        }

        $arguments = $ancestor->getActiveTemplateTypeMap();

        return TypeTraverser::map($type, static function (Type $member, callable $traverse) use ($arguments, $declaring): Type {
            $argument = $member instanceof TemplateType && $declaring === $member->getScope()->getClassName() && null === $member->getScope()->getFunctionName() ? $arguments->getType($member->getName()) : null;

            return !$argument instanceof Type || $argument instanceof ErrorType ? $traverse($member) : $argument;
        });
    }

    private static function isListOrStringMapOfObjects(Type $array): bool
    {
        if ($array->isConstantArray()->yes()) {
            return false;
        }

        $keyedAllowed = $array->isList()->yes() || $array->getIterableKeyType()->isString()->yes();

        return $keyedAllowed && $array->getIterableValueType()->isObject()->yes();
    }
}
