<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node\Expr\Assign;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Variable;

final readonly class PhpCommands
{
    // Because only these calls name the class of the service a chain configures: the argument's name and position.
    private const array CLASS_ARGUMENTS = ['set' => ['class', 1], 'load' => ['namespace', 0], 'instanceof' => ['fqcn', 0], 'class' => ['class', 0]];

    // Because a tag on defaults() reaches the services the file defines, not one service of its own.
    private const string DEFAULTS = 'defaults';

    // Because defaults reach the services set(), load() and class() define, but no instanceof() condition.
    private const array SERVICES_OF_DEFAULTS = ['set', 'load', 'class'];

    public function __construct(private ApplicationClass $application, private PhpNodes $nodes)
    {
    }

    public function inArrayItem(ArrayItem $item): ?string
    {
        if (!$item->value instanceof Array_ || !$this->tagsACommand($item->value)) {
            return null;
        }

        $class = $this->nodes->referenceIn($this->nodes->valueOf($item->value, 'class')) ?? $this->nodes->referenceIn($item->key);

        return $this->findingFor($class);
    }

    public function inCall(MethodCall|NullsafeMethodCall $call, Assignments $assignments): ?string
    {
        $naming = $this->isCommandTag($call) ? $this->namingCallOf($call->var, $assignments) : null;

        return null === $naming || self::DEFAULTS === $this->nodes->methodOf($naming) ? null : $this->findingFor($this->classNamedBy($naming, $assignments));
    }

    // Because Symfony gives each service the defaults() last called before it, a defaults() call starts the defaults of the services after it; one with arguments configures a route.
    /**
     * @param list<MethodCall|NullsafeMethodCall> $calls
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    public function defaultsIn(array $calls): array
    {
        $defaults = array_values(array_filter($calls, fn (MethodCall|NullsafeMethodCall $call): bool => self::DEFAULTS === $this->nodes->methodOf($call) && [] === $call->args));
        usort($defaults, static fn (MethodCall|NullsafeMethodCall $one, MethodCall|NullsafeMethodCall $other): int => $one->name->getStartFilePos() <=> $other->name->getStartFilePos());

        return $defaults;
    }

    /**
     * @param list<MethodCall|NullsafeMethodCall> $calls
     *
     * @return list<MethodCall|NullsafeMethodCall>
     */
    public function taggedDefaultsIn(array $calls, Assignments $assignments): array
    {
        $tagged = [];

        foreach ($calls as $call) {
            $naming = $this->isCommandTag($call) ? $this->namingCallOf($call->var, $assignments) : null;

            if (null !== $naming && self::DEFAULTS === $this->nodes->methodOf($naming)) {
                $tagged[] = $naming;
            }
        }

        return $tagged;
    }

    /**
     * @param list<MethodCall|NullsafeMethodCall> $defaults
     * @param list<MethodCall|NullsafeMethodCall> $taggedDefaults
     */
    public function inServiceOfTaggedDefaults(MethodCall|NullsafeMethodCall $call, array $defaults, array $taggedDefaults, Assignments $assignments): ?string
    {
        if (!in_array($this->nodes->methodOf($call), self::SERVICES_OF_DEFAULTS, true)) {
            return null;
        }

        $governing = array_last(array_filter($defaults, static fn (MethodCall|NullsafeMethodCall $default): bool => $default->name->getStartFilePos() < $call->name->getStartFilePos()));

        return null !== $governing && in_array($governing, $taggedDefaults, true) ? $this->findingFor($this->classNamedBy($call, $assignments)) : null;
    }

    // Because Symfony takes a tag as its name, as a map with a name key, or as a map keyed by its name.
    private function tagsACommand(Array_ $definition): bool
    {
        $tags = $this->nodes->valueOf($definition, 'tags');

        return $tags instanceof Array_ && array_any($tags->items, fn (ArrayItem $tag): bool => ApplicationClass::COMMAND_TAG === $this->nodes->referenceIn($tag->value)
            || ($tag->value instanceof Array_ && (ApplicationClass::COMMAND_TAG === $this->nodes->referenceIn($this->nodes->valueOf($tag->value, 'name')) || $this->nodes->valueOf($tag->value, ApplicationClass::COMMAND_TAG) instanceof Expr)));
    }

    private function isCommandTag(MethodCall|NullsafeMethodCall $call): bool
    {
        return 'tag' === $this->nodes->methodOf($call) && ApplicationClass::COMMAND_TAG === $this->nodes->referenceIn($this->nodes->argument($call, 'name', 0));
    }

    // Because a variable may hold the configurator, also when it is assigned from itself ($command = $command->autowire()), the chain is followed through the assignment that ends before each use.
    private function namingCallOf(Expr $chain, Assignments $assignments): MethodCall|NullsafeMethodCall|null
    {
        $start = $this->namingCallOrRoot($chain);

        while ($start instanceof Variable && is_string($start->name)) {
            $assigned = $assignments->lastBefore($start->name, $start);
            $start = $assigned instanceof Assign ? $this->namingCallOrRoot($assigned->expr) : null;
        }

        return $start instanceof MethodCall || $start instanceof NullsafeMethodCall ? $start : null;
    }

    // Because the nearest set(), load(), instanceof(), class() or defaults() names what the rest of the chain configures, the other calls' arguments do not count.
    private function namingCallOrRoot(Expr $chain): Expr
    {
        while (($chain instanceof MethodCall || $chain instanceof NullsafeMethodCall) && !$this->namesTheService($chain)) {
            $chain = $chain->var;
        }

        return $chain;
    }

    private function namesTheService(MethodCall|NullsafeMethodCall $call): bool
    {
        $method = $this->nodes->methodOf($call) ?? '';

        return isset(self::CLASS_ARGUMENTS[$method]) || self::DEFAULTS === $method;
    }

    private function classNamedBy(MethodCall|NullsafeMethodCall $call, Assignments $assignments): ?string
    {
        $method = $this->nodes->methodOf($call) ?? '';

        if (!isset(self::CLASS_ARGUMENTS[$method])) {
            return null;
        }

        [$name, $position] = self::CLASS_ARGUMENTS[$method];

        // Because set('Foo') without a class defines the service of class Foo.
        return $this->nodes->referenceIn($assignments->valueOf($this->nodes->argument($call, $name, $position) ?? ('set' === $method ? $this->nodes->argument($call, 'id', 0) : null)));
    }

    private function findingFor(?string $class): ?string
    {
        return $this->application->isNamedBy($class) ? sprintf('service registers %s as a console command in config; %s', $class, ApplicationClass::COMMAND_RULE) : null;
    }
}
