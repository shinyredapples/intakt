<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Intakt\Kernel as IntaktKernel;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;

// Intakt's kernel is final, so a kernel whose chosen services are never reset has to be built beside it; it is what the "fails when a reset is removed" tests run.
final class WorkerKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @var list<string>
     */
    private readonly array $unresetServices;

    public function __construct(string $environment, bool $debug, string ...$unresetServices)
    {
        parent::__construct($environment, $debug);
        $this->unresetServices = array_values($unresetServices);
    }

    public function getCacheDir(): string
    {
        return parent::getCacheDir().'/worker-'.md5(serialize($this->unresetServices));
    }

    protected function build(ContainerBuilder $container): void
    {
        IntaktKernel::addApplicationPasses($container);
        // Priority 0, because the framework's pass that collects the kernel.reset tags runs at -32 and must find the tag already gone.
        $container->addCompilerPass(new KeepStateOf($this->unresetServices), PassConfig::TYPE_BEFORE_OPTIMIZATION, 0);
    }
}
