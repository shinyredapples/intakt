<?php

declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Command\ConsumeMessagesCommand;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

// A consumer for ReleaseImageMemoryTest: run as `php -d memory_limit=<limit> memory-ceiling-consumer.php <bytes> messenger:consume memory --memory-limit=<ceiling>M`, it queues two messages whose handler keeps <bytes> allocated, so the worker holds them when it checks its ceiling after the first message.
require dirname(__DIR__, 5).'/vendor/autoload.php';

$arguments = $argv ?? [];
$bytes = (int) ($arguments[1] ?? 0);
$kept = new ArrayObject();
$transport = new InMemoryTransport();
$transport->send(new Envelope(new stdClass()));
$transport->send(new Envelope(new stdClass()));

$bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([stdClass::class => [
    static function () use ($kept, $bytes): void {
        $kept->append(str_repeat('x', $bytes));
        echo 'handled a message holding ', memory_get_usage(true), " bytes\n";
    },
]]))]);

$application = new Application();
$application->setAutoExit(false);
$application->addCommand(new ConsumeMessagesCommand(
    new RoutableMessageBus(new ServiceLocator([]), $bus),
    new ServiceLocator(['memory' => static fn (): InMemoryTransport => $transport]),
    new EventDispatcher(),
));
$exit = $application->run(new ArgvInput([__FILE__, ...array_slice($arguments, 2)]));

echo 'left in the queue: ', count($transport->getSent()) - count($transport->getAcknowledged()), "\n";

exit($exit);
