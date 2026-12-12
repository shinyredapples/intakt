<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Infrastructure\RegisterTrackedAsyncReceiverPass;
use Intakt\Core\Platform\Infrastructure\TrackedAsyncReceiver;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[CoversClass(RegisterTrackedAsyncReceiverPass::class)]
#[UsesClass(TrackedAsyncReceiver::class)]
final class RegisterTrackedAsyncReceiverPassTest extends KernelTestCase
{
    public function testConsumersOfTheAsyncQueueTakeTheTrackedReceiver(): void
    {
        self::assertInstanceOf(TrackedAsyncReceiver::class, $this->receivers()('async'));
    }

    public function testConsumersOfTheFailedQueueKeepItsOwnTransport(): void
    {
        self::assertNotInstanceOf(TrackedAsyncReceiver::class, $this->receivers()('failed'));
    }

    public function testReceiversWithoutTheAsyncTransportStopTheBuild(): void
    {
        $container = new ContainerBuilder();
        $container->register('messenger.receiver_locator')->setArguments([['failed' => new Reference('messenger.transport.failed')]]);

        $this->expectException(RuntimeException::class);

        new RegisterTrackedAsyncReceiverPass()->process($container);
    }

    // Called rather than asked with get(), because the static analysis would read the transport name as a container service id.
    /**
     * @return ServiceLocator<object>
     */
    private function receivers(): ServiceLocator
    {
        $receivers = self::getContainer()->get('messenger.receiver_locator');
        self::assertInstanceOf(ServiceLocator::class, $receivers);

        return $receivers;
    }
}
