<?php

// AmpSql transport: a worker with fetch_size 2 stops after the first message (--limit=1), then another consumer asks for the next message.
// Needs symfony/amp-sql-messenger with amphp/postgres (or amphp/mysql) and a database in MESSENGER_AMP_SQL_DSN
// (for example amp-postgres://postgres:password@localhost:5432/postgres).
// Usage: php reproduce.php [<vendor/autoload.php>] (without it, Intakt's own autoloader, as intakt:upstream:run needs)
// Prints REPRODUCTION PASSES as its last line only when the stopped worker handled message 1 alone and the other consumer gets message 2 at once.

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\AmpSql\Transport\AmpSqlTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

require $argv[1] ?? dirname(__DIR__, 2).'/vendor/autoload.php';

final class AmpSqlReproductionPing
{
    public function __construct(public int $n)
    {
    }
}

$dsn = getenv('MESSENGER_AMP_SQL_DSN') ?: 'amp-postgres://postgres:password@localhost:5432/postgres';
$options = ['queue_name' => 'repro_'.bin2hex(random_bytes(4)), 'table_name' => 'messenger_amp_repro'];
$factory = new AmpSqlTransportFactory();

$first = $factory->createTransport($dsn, $options, new PhpSerializer());
$first->send(new Envelope(new AmpSqlReproductionPing(1)));
$first->send(new Envelope(new AmpSqlReproductionPing(2)));

$handled = [];
$bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([AmpSqlReproductionPing::class => [static function (AmpSqlReproductionPing $ping) use (&$handled) { $handled[] = $ping->n; }]]))]);
$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
(new Worker(['async' => $first], $bus, $dispatcher))->run(['sleep' => 0, 'fetch_size' => 2]);
echo 'The stopped worker handled: ', implode(', ', $handled), "\n";

// A message 1 that failed before its handler also stops the worker, and then message 2 arriving shows nothing.
if ([1] !== $handled) {
    echo "Unexpected handling: the worker had to handle message 1 alone, so delivery was not checked.\nREPRODUCTION FAILS\n";
    exit(1);
}

$other = $factory->createTransport($dsn, $options, new PhpSerializer());
$received = [];
$start = microtime(true);
while (!$received && microtime(true) - $start < 2) {
    foreach ($other->get() as $envelope) {
        $received[] = $envelope->getMessage()->n;
        $other->ack($envelope);
    }
    usleep(100000);
}
$other->close();

if ([2] === $received) {
    echo "Another consumer got message 2 at once.\nREPRODUCTION PASSES\n";
    exit(0);
}

echo "Another consumer got nothing within 2 s: message 2 stays hidden until redeliver_timeout (3600 s).\nREPRODUCTION FAILS\n";
exit(1);
