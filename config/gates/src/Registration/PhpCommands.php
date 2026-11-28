<?php

declare(strict_types=1);

namespace Intakt\Gates\Registration;

use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Variable;

final readonly class PhpCommands
{
    // Because only these calls name the class of the service a chain configures: the argument's name and position.
    private const array CLASS_ARGUMENTS = ['set' => ['class', 1], 'load' => ['namespace', 0], 'instanceof' => ['fqcn', 0]];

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
        if ('tag' !== $this->nodes->methodOf($call) || ApplicationClass::COMMAND_TAG !== $this->nodes->referenceIn($this->nodes->argument($call, 'name', 0))) {
            return null;
        }

        return $this->findingFor($this->serviceClassOf($call->var, $assignments));
    }

    // Because Symfony takes a tag as its name, as a map with a name key, or as a map keyed by its name.
    private function tagsACommand(Array_ $definition): bool
    {
        $tags = $this->nodes->valueOf($definition, 'tags');

        return $tags instanceof Array_ && array_any($tags->items, fn (ArrayItem $tag): bool => ApplicationClass::COMMAND_TAG === $this->nodes->referenceIn($tag->value)
            || ($tag->value instanceof Array_ && (ApplicationClass::COMMAND_TAG === $this->nodes->referenceIn($this->nodes->valueOf($tag->value, 'name')) || $this->nodes->valueOf($tag->value, ApplicationClass::COMMAND_TAG) instanceof Expr)));
    }

    private function findingFor(?string $class): ?string
    {
        return $this->application->isNamedBy($class) ? sprintf('service registers %s as a console command in config; %s', $class, ApplicationClass::COMMAND_RULE) : null;
    }

    // Because a variable may hold the configurator, the chain is followed through its last assignment, each variable once.
    private function serviceClassOf(Expr $chain, Assignments $assignments): ?string
    {
        $start = $this->namingCallOrRoot($chain);
        $followed = [];

        while ($start instanceof Variable && is_string($start->name) && !isset($followed[$start->name])) {
            $followed[$start->name] = true;
            $assigned = $assignments->lastBefore($start->name, $start->getStartLine());
            $start = $assigned instanceof Assign ? $this->namingCallOrRoot($assigned->expr) : null;
        }

        return $start instanceof MethodCall || $start instanceof NullsafeMethodCall ? $this->classNamedBy($start) : null;
    }

    // Because the nearest set(), load() or instanceof() names the service the rest of the chain configures, the other calls' arguments do not count.
    private function namingCallOrRoot(Expr $chain): Expr
    {
        while (($chain instanceof MethodCall || $chain instanceof NullsafeMethodCall) && !isset(self::CLASS_ARGUMENTS[$this->nodes->methodOf($chain) ?? ''])) {
            $chain = $chain->var;
        }

        return $chain;
    }

    private function classNamedBy(MethodCall|NullsafeMethodCall $call): ?string
    {
        $method = $this->nodes->methodOf($call) ?? '';
        [$name, $position] = self::CLASS_ARGUMENTS[$method];

        // Because set('Foo') without a class defines the service of class Foo.
        return $this->nodes->referenceIn($this->nodes->argument($call, $name, $position) ?? ('set' === $method ? $this->nodes->argument($call, 'id', 0) : null));
    }
}
