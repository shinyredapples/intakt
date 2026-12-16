<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final readonly class KeepStateOf implements CompilerPassInterface
{
    /**
     * @param list<string> $serviceIds
     */
    public function __construct(private array $serviceIds)
    {
    }

    public function process(ContainerBuilder $container): void
    {
        foreach ($this->serviceIds as $serviceId) {
            $container->getDefinition($serviceId)->clearTag('kernel.reset');
        }
    }
}
