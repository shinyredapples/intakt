<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;

// Puts TrackedAsyncReceiver in place of the async transport among the receivers MessengerPass collected for the consumers; the transport keeps its receiver tag, because Doctrine's schema listener finds the queue table through it.
final class RegisterTrackedAsyncReceiverPass implements CompilerPassInterface
{
    private const string RECEIVERS = 'messenger.receiver_locator';

    public function process(ContainerBuilder $container): void
    {
        $locator = $container->getDefinition(self::RECEIVERS);
        /** @var array<string, Reference> $receivers */
        $receivers = $locator->getArgument(0);

        if (!in_array(TrackedAsyncReceiver::TRANSPORT, array_map(strval(...), $receivers), true)) {
            throw new RuntimeException(sprintf('The receivers in "%s" hold no "%s" to track; the pass must run after MessengerPass.', self::RECEIVERS, TrackedAsyncReceiver::TRANSPORT));
        }

        $tracked = new Reference(TrackedAsyncReceiver::class);
        $locator->replaceArgument(0, array_map(static fn (Reference $receiver): Reference => TrackedAsyncReceiver::TRANSPORT === (string) $receiver ? $tracked : $receiver, $receivers));
    }
}
