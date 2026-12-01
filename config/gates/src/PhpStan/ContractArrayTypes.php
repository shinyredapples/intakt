<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\ConditionalType;
use PHPStan\Type\ConditionalTypeForParameter;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\UnionType;

final class ContractArrayTypes
{
    // a nullable or union type crosses the boundary in each of its members, and a conditional type in each of its branches, so each is judged on its own, as is what a late type such as static::ITEMS stands for
    public static function isRefused(Type $type): bool
    {
        $branches = match (true) {
            $type instanceof UnionType => $type->getTypes(),
            $type instanceof ConditionalType, $type instanceof ConditionalTypeForParameter => [$type->getIf(), $type->getElse()],
            $type instanceof LateResolvableType => [$type->resolve()],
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
