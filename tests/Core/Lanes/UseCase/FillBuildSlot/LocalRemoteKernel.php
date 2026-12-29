<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Git\Infrastructure\GitBuildCheckout;
use Intakt\Core\Git\UseCase\PushBranch\PushBranch;
use Intakt\Kernel as IntaktKernel;
use Intakt\Tests\Core\Build\LocalRemoteCheckout;
use Intakt\Tests\Core\Build\LocalRemotePush;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;

// Intakt's configuration with the git steps of a build pointed at a local repository, because the build lane always builds from the project's GitHub address.
final class LocalRemoteKernel extends Kernel
{
    use MicroKernelTrait {
        registerContainerConfiguration as private registerIntaktConfiguration;
    }

    public const string REPOSITORY_VARIABLE = 'LABELLED_SHARE_REMOTE';

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $this->registerIntaktConfiguration($loader);
        $loader->load(static function (ContainerBuilder $container): void {
            $repository = '%env('.self::REPOSITORY_VARIABLE.')%';
            $container->register(LocalRemoteCheckout::class, LocalRemoteCheckout::class)
                ->setDecoratedService(GitBuildCheckout::class)
                ->setArguments([new Reference('.inner'), $repository]);
            $container->register(LocalRemotePush::class, LocalRemotePush::class)
                ->setDecoratedService(PushBranch::class)
                ->setArguments([new Reference('.inner'), $repository]);
        });
    }

    protected function build(ContainerBuilder $container): void
    {
        IntaktKernel::addApplicationPasses($container);
    }
}
