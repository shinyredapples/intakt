<?php
// reproduce.php [vendor/autoload.php] [mongodb uri]
// Stopping after one message leaves the rest of the fetched batch unstarted, so another consumer must be able to get it.
require $argv[1] ?? dirname(__DIR__, 2).'/vendor/autoload.php';

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\MongoDb\Transport\MongoDbTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

final class Ping { public function __construct(public int $n) {} }

$uri = $argv[2] ?? 'mongodb://localhost:27017';
$dsn = rtrim($uri, '/').'/reproduce?collection=m'.bin2hex(random_bytes(4));
$make = fn () => (new MongoDbTransportFactory())->createTransport($dsn, [], new PhpSerializer());

try {
    $worker = $make();
    foreach ([1, 2, 3] as $n) {
        $worker->send(new Envelope(new Ping($n)));
    }
} catch (Throwable $e) {
    echo 'Needs ext-mongodb, symfony/mongodb-messenger and a MongoDB server: '.$e->getMessage()."\nREPRODUCTION NOT RUN\n";
    exit(2);
}
$handled = [];
$bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([Ping::class => [function (Ping $p) use (&$handled) { $handled[] = $p->n; }]]))]);
$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
(new Worker(['async' => $worker], $bus, $dispatcher))->run(['sleep' => 0, 'fetch_size' => 3]);
echo 'The stopped worker handled: '.implode(',', $handled)."\n";

$other = $make();
$got = [];
$start = microtime(true);
while (microtime(true) - $start < 2 && count($got) < 2) {
    foreach ($other->get() as $envelope) { $got[] = $envelope->getMessage()->n; $other->ack($envelope); }
    usleep(100000);
}
sort($got);
if (1 === count($handled) && array_values(array_diff([1, 2, 3], $handled)) === $got) {
    printf("Another consumer got messages %s at once.\nREPRODUCTION PASSES\n", implode(',', $got));
    exit(0);
}
printf("Another consumer got [%s] within 2 s: the unstarted messages stay claimed by the stopped worker until redeliver_timeout (3600 s).\nREPRODUCTION FAILS\n", implode(',', $got));
exit(1);
