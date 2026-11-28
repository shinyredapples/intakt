<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;

final readonly class PhpNodes
{
    // Because PHP resolves method names in any letter case, ->Tag() calls the same method as ->tag().
    public function methodOf(MethodCall|NullsafeMethodCall $call): ?string
    {
        return $call->name instanceof Identifier ? $call->name->toLowerString() : null;
    }

    // Because a controller is a class, a Class::method string or a [class, method] list.
    public function referenceIn(?Expr $value): ?string
    {
        return match (true) {
            $value instanceof ClassConstFetch && $value->class instanceof Name && $value->name instanceof Identifier && 'class' === $value->name->toLowerString() => $value->class->toString(),
            $value instanceof String_ => $value->value,
            $value instanceof Array_ => $this->referenceIn(array_first($value->items)?->value),
            default => null,
        };
    }

    public function valueOf(Array_ $array, string $key): ?Expr
    {
        return array_find($array->items, static fn (ArrayItem $item): bool => $item->key instanceof String_ && $key === $item->key->value)?->value;
    }

    // Because Symfony's configurators take each argument by name or by position, and ->method(...) passes none.
    public function argument(MethodCall|NullsafeMethodCall $call, string $name, int $position): ?Expr
    {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        $arguments = $call->getArgs();
        $named = array_find($arguments, static fn (Arg $argument): bool => $argument->name?->toString() === $name);

        if (null !== $named) {
            return $named->value;
        }

        $positional = $arguments[$position] ?? null;

        return null !== $positional && null === $positional->name ? $positional->value : null;
    }
}
