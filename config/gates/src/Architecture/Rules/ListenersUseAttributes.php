<?php

declare(strict_types=1);

namespace Intakt\Gates\Architecture\Rules;

use Arkitect\Rules\DSL\ArchRule;
use Arkitect\Rules\Rule;
use Intakt\Gates\Architecture\ArchitectureRule;
use Intakt\Gates\Architecture\EveryClass;
use Intakt\Gates\Architecture\NotAnEventSubscriber;

final readonly class ListenersUseAttributes implements ArchitectureRule
{
    public function rule(): ArchRule
    {
        // An interface of src/ that extends it is refused too, because a class implementing that interface subscribes without naming EventSubscriberInterface.
        return Rule::allClasses()
            ->that(new EveryClass())
            ->should(new NotAnEventSubscriber())
            ->because('listeners use Symfony\'s attributes: declare each listener method with #[AsEventListener] instead of implementing EventSubscriberInterface');
    }
}
