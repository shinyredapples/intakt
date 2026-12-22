<?php

declare(strict_types=1);

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Execution\MessageExecutionStrategyInterface;
use Symfony\Component\Messenger\Execution\ParallelExecutionStrategy;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

/**
 * The handlers the failed envelope names as done, which is the envelope the retry listener sends back to the transport.
 *
 * @return list<string>
 */
function handlersARetrySkips(MessageBusInterface $bus, ?MessageExecutionStrategyInterface $strategy): array
{
    $transport = new InMemoryTransport();
    $transport->send(new Envelope(new stdClass()));
    $done = [];
    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
    $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$done): void {
        $done = array_map(static fn (HandledStamp $stamp): string => $stamp->getHandlerName(), $event->getEnvelope()->all(HandledStamp::class));
    });

    (new Worker(['async' => $transport], $bus, $dispatcher, messageExecutionStrategy: $strategy))->run(['sleep' => 0]);

    return $done;
}

$bus = (require __DIR__.'/console.php')->getContainer()->get('messenger.routable_message_bus');
$parallel = new ParallelExecutionStrategy(__DIR__.'/console.php', 2);

$serialDone = handlersARetrySkips($bus, null);
$parallelDone = handlersARetrySkips($bus, $parallel);
$parallel->shutdown();

echo 'Handlers a retry skips after messenger:consume: '.count($serialDone).PHP_EOL;
echo 'Handlers a retry skips after messenger:consume --concurrency=2: '.count($parallelDone).PHP_EOL;

if (1 === count($serialDone) && $serialDone === $parallelDone) {
    echo 'REPRODUCTION PASSES'.PHP_EOL;
    exit(0);
}

echo 'The parallel worker answers with the envelope it was sent, so the handler that succeeded runs again on the retry.'.PHP_EOL;
echo 'REPRODUCTION FAILS'.PHP_EOL;
exit(1);
