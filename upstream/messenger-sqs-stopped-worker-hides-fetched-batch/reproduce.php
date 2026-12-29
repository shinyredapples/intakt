<?php
// usage: php reproduce.php <autoload> <fetch_size> [visibility_timeout]
// Needs an SQS endpoint, here ElasticMQ: SQS_ENDPOINT=host:port (default localhost:9324).
// Sends Ping(1..3) to a fresh ElasticMQ queue, runs a real Worker with StopWorkerOnMessageLimitListener(1)
// (what messenger:consume --limit=1 --fetch-size=N hands the worker), prints the queue counters right
// after the worker stopped, then a second worker (new connection) polls get() every 250 ms for up to 60 s
// and reports when each remaining message came back.
require $argv[1];

use AsyncAws\Sqs\SqsClient;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\AmazonSqs\Transport\AmazonSqsTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

final class Ping { public function __construct(public int $n) {} }

$fetchSize = (int) $argv[2];
$vt = $argv[3] ?? null;
$q = 'q'.bin2hex(random_bytes(4));
$endpoint = getenv('SQS_ENDPOINT') ?: 'localhost:9324';
$dsn = "sqs://$endpoint/$q?sslmode=disable&access_key=x&secret_key=y&region=elasticmq&wait_time=1&poll_timeout=2".(null !== $vt ? "&visibility_timeout=$vt" : '');
$ser = new PhpSerializer();
$make = fn () => (new AmazonSqsTransportFactory())->createTransport($dsn, [], $ser);
$sqs = new SqsClient(['endpoint' => "http://$endpoint", 'accessKeyId' => 'x', 'accessKeySecret' => 'y', 'region' => 'elasticmq']);
$counters = function () use ($sqs, $q) {
    $a = $sqs->getQueueAttributes(['QueueUrl' => $sqs->getQueueUrl(['QueueName' => $q])->getQueueUrl(), 'AttributeNames' => ['All']])->getAttributes();
    return sprintf('visible=%s in-flight=%s', $a['ApproximateNumberOfMessages'], $a['ApproximateNumberOfMessagesNotVisible']);
};

$a = $make();
foreach ([1, 2, 3] as $n) { $a->send(new Envelope(new Ping($n))); }

$handled = [];
$bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([Ping::class => [function (Ping $p) use (&$handled) { $handled[] = $p->n; }]]))]);
$d = new EventDispatcher();
$d->addSubscriber(new StopWorkerOnMessageLimitListener(1));
(new Worker(['async' => $a], $bus, $d))->run(['sleep' => 0, 'fetch_size' => $fetchSize]);
$stopped = microtime(true);
printf("[fetch_size=%d visibility_timeout=%s] first worker handled [%s]; queue after stop: %s\n", $fetchSize, $vt ?? 'queue default', implode(',', $handled), $counters());

$b = $make();
$seen = [];
while (count($seen) < 2 && microtime(true) - $stopped < 60) {
    foreach ($b->get() as $env) {
        $n = $env->getMessage()->n;
        $t = microtime(true) - $stopped;
        $seen[] = sprintf('Ping(%d) at %.1f s', $n, $t);
        $b->ack($env);
    }
    usleep(250000);
}
printf("  second worker: %s -> %s\n", $seen ? implode(', ', $seen) : 'nothing', count($seen) < 2 ? sprintf('missing after %.1f s', microtime(true) - $stopped) : 'done');
$b->close();
