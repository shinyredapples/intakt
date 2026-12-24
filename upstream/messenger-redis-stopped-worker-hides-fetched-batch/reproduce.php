<?php

// Needs symfony/redis-messenger, ext-redis and a Redis server in MESSENGER_REDIS_DSN (for example redis://localhost:6379).
// The second consumer needs another name: one with the same name reads the pending entries at once, which would hide the bug.

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

final class RedisReproductionPing
{
    public function __construct(public int $n)
    {
    }
}

$invalidSetup = static function (string $reason): never {
    fwrite(\STDERR, "Invalid setup, nothing reproduced: $reason\n");
    exit(2);
};

$server = getenv('MESSENGER_REDIS_DSN') ?: 'redis://localhost:6379';
// The transport takes the stream from the first path segment, so a DSN with a path, query or fragment could send the test messages to a stream in use.
if (!preg_match('~^[a-z]+://[^/?#]+/?$~D', $server)) {
    $invalidSetup('MESSENGER_REDIS_DSN must name one server only, without a stream path, query or fragment.');
}
$dsn = rtrim($server, '/').'/repro'.bin2hex(random_bytes(4));
$transport = static fn (string $consumer) => (new RedisTransportFactory())->createTransport($dsn, ['group' => 'g', 'consumer' => $consumer], new PhpSerializer());

$first = $transport('worker-a');
$first->send(new Envelope(new RedisReproductionPing(1)));
$first->send(new Envelope(new RedisReproductionPing(2)));

$handled = [];
$bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([RedisReproductionPing::class => [static function (RedisReproductionPing $ping) use (&$handled) { $handled[] = $ping->n; }]]))]);
$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
(new Worker(['async' => $first], $bus, $dispatcher))->run(['sleep' => 0, 'fetch_size' => 2]);
echo 'The stopped worker handled: ', implode(', ', $handled), "\n";
if ([1] !== $handled) {
    $invalidSetup('the first worker must handle message 1 and stop.');
}

$other = $transport('worker-b');
$received = [];
$start = microtime(true);
while (!$received && microtime(true) - $start < 2) {
    foreach ($other->get() as $envelope) {
        $received[] = $envelope->getMessage()->n;
        $other->ack($envelope);
    }
    usleep(100000);
}

if ([2] === $received) {
    echo "Another consumer got message 2 at once.\nREPRODUCTION PASSES\n";
    exit(0);
}

if ([] !== $received) {
    $invalidSetup('the other consumer got something else than message 2: '.implode(', ', $received).'.');
}

echo "Another consumer got nothing within 2 s: message 2 stays in the pending list of worker-a until redeliver_timeout (3600 s).\nREPRODUCTION FAILS\n";
exit(1);
