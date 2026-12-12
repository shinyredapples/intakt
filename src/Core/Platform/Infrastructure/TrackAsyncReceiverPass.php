<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Contract\PlatformServices;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

// Swaps only the consumers' receiver lookup, so sending, the failure transport and every reader of messenger.transport.async keep the transport itself. After MessengerPass, which fills the lookup.
final class TrackAsyncReceiverPass implements CompilerPassInterface
{
    private const string TRANSPORT = 'messenger.transport.async';

    private const string RECEIVERS = 'messenger.receiver_locator';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::TRANSPORT) || !$container->hasDefinition(self::RECEIVERS)) {
            return;
        }

        $this->registerTheTrackedReceiver($container);
        $this->consumeThroughTheTrackedReceiver($container);
        $this->handTheTransportToRecovery($container);
    }

    private function registerTheTrackedReceiver(ContainerBuilder $container): void
    {
        $container->register(PlatformServices::ASYNC_RECEIVER, ReceiverInterface::class)
            ->setFactory([TrackedAsyncReceiver::class, 'around'])
            ->setArguments([new Reference(self::TRANSPORT), new Reference(AsyncDeliveryLocks::class)]);
    }

    private function consumeThroughTheTrackedReceiver(ContainerBuilder $container): void
    {
        $locator = $container->getDefinition(self::RECEIVERS);
        $receivers = $locator->getArgument(0);

        if (!is_array($receivers)) {
            return;
        }

        foreach ($receivers as $name => $receiver) {
            if ($receiver instanceof Reference && self::TRANSPORT === (string) $receiver) {
                $receivers[$name] = new Reference(PlatformServices::ASYNC_RECEIVER);
            }
        }

        $locator->replaceArgument(0, $receivers);
    }

    // The transport's own DSN, options and serializer, so recovery reads the table and queue its consumers read and decodes rows as they do.
    private function handTheTransportToRecovery(ContainerBuilder $container): void
    {
        $transport = $container->getDefinition(self::TRANSPORT);

        $container->getDefinition(AbandonedAsyncDeliveries::class)
            ->setArgument('$dsn', $transport->getArgument(0))
            ->setArgument('$options', $transport->getArgument(1))
            ->setArgument('$serializer', $transport->getArgument(2));
    }
}
