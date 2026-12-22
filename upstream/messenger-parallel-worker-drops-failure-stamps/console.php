<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Contracts\Service\ContainerProviderInterface;

// The console entry point a parallel worker process loads for its bus: the first handler of the message succeeds, the second one fails.
$container = new Container();
$container->set('messenger.routable_message_bus', new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
    stdClass::class => [
        new HandlerDescriptor(static fn (stdClass $message): string => 'sent', ['alias' => 'succeeds']),
        new HandlerDescriptor(static fn (stdClass $message) => throw new RuntimeException('not now'), ['alias' => 'fails']),
    ],
]))]));

return new class($container) implements ContainerProviderInterface {
    public function __construct(private Container $container)
    {
    }

    public function getContainer(): Container
    {
        return $this->container;
    }
};
