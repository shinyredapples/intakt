<?php

declare(strict_types=1);

namespace Intakt\Gates\PhpStan;

use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedParameterReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Type\Type;

final class ContractSignatureTypes
{
    /**
     * @param list<string> $promoted
     *
     * @return list<array{string, Type}>
     */
    public static function of(string $method, ClassReflection $class, array $promoted): array
    {
        $name = sprintf('Method %s::%s()', $class->getDisplayName(), $method);
        $typed = [];

        foreach ($class->getNativeMethod($method)->getVariants() as $variant) {
            $typed = [...$typed, ...self::parameterTypes($variant, $name, $promoted), ...self::writtenTypes($variant, $name), [$name.' returns', $variant->getReturnType()]];
        }

        return $typed;
    }

    // PHPStan types a promoted parameter like its property, so a parameter the constructor promotes is judged by its @param in promotedInputFindings() instead
    /**
     * @param list<string> $promoted
     *
     * @return list<array{string, Type}>
     */
    private static function parameterTypes(ParametersAcceptor $variant, string $method, array $promoted): array
    {
        $kept = array_filter($variant->getParameters(), static fn (ParameterReflection $parameter): bool => !in_array($parameter->getName(), $promoted, true));

        return array_values(array_map(static fn (ParameterReflection $parameter): array => [sprintf('%s parameter $%s is typed', $method, $parameter->getName()), $parameter->getType()], $kept));
    }

    // because a by-reference parameter hands its @param-out type back to the caller, whatever type it takes
    /**
     * @return list<array{string, Type}>
     */
    private static function writtenTypes(ParametersAcceptor $variant, string $method): array
    {
        $typed = [];

        foreach ($variant->getParameters() as $parameter) {
            $written = $parameter instanceof ExtendedParameterReflection ? $parameter->getOutType() : null;

            if ($written instanceof Type) {
                $typed[] = [sprintf('%s parameter $%s is written as', $method, $parameter->getName()), $written];
            }
        }

        return $typed;
    }
}
