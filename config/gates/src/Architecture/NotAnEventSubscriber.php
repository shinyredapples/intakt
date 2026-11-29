<?php

declare(strict_types=1);

namespace Intakt\Gates\Architecture;

use Arkitect\Analyzer\ClassDescription;
use Arkitect\Analyzer\FullyQualifiedClassName;
use Arkitect\Expression\Description;
use Arkitect\Expression\Expression;
use Arkitect\Rules\Violation;
use Arkitect\Rules\ViolationMessage;
use Arkitect\Rules\Violations;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class NotAnEventSubscriber implements Expression
{
    public function describe(ClassDescription $theClass, string $because): Description
    {
        $verb = $theClass->isInterface() ? 'extend' : 'implement';

        return new Description('should not '.$verb.' '.EventSubscriberInterface::class, $because);
    }

    public function evaluate(ClassDescription $theClass, Violations $violations, string $because): void
    {
        if (!$this->namesEventSubscriber([...$theClass->getInterfaces(), ...$theClass->getExtends()])) {
            return;
        }

        $violations->add(Violation::create(
            $theClass->getFQCN(),
            ViolationMessage::selfExplanatory($this->describe($theClass, $because)),
            $theClass->getFilePath(),
        ));
    }

    /**
     * @param list<FullyQualifiedClassName> $names
     */
    private function namesEventSubscriber(array $names): bool
    {
        // PHP resolves class names case-insensitively, so `eventsubscriberinterface` is the same interface; Arkitect's own NotImplement compares them case-sensitively.
        return array_any($names, static fn (FullyQualifiedClassName $name): bool => 0 === strcasecmp(EventSubscriberInterface::class, $name->toString()));
    }
}
