<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;

// Because Symfony gives each service the defaults() last called before it, a tag on defaults() reaches only the services defined after it, until the next defaults().
final readonly class PhpDefaults
{
    /**
     * @param list<MethodCall|NullsafeMethodCall> $calls
     * @param list<MethodCall|NullsafeMethodCall> $tagged
     */
    public function __construct(private array $calls, private array $tagged)
    {
    }

    // The method name's position orders the calls, because a chained ->defaults()->tag(...)->set() starts where its defaults() starts.
    public function tagCommandsOf(MethodCall|NullsafeMethodCall $service): bool
    {
        $before = array_filter($this->calls, static fn (MethodCall|NullsafeMethodCall $defaults): bool => $defaults->name->getStartFilePos() < $service->name->getStartFilePos());
        usort($before, static fn (MethodCall|NullsafeMethodCall $one, MethodCall|NullsafeMethodCall $other): int => $one->name->getStartFilePos() <=> $other->name->getStartFilePos());
        $governing = array_last($before);

        return null !== $governing && in_array($governing, $this->tagged, true);
    }
}
