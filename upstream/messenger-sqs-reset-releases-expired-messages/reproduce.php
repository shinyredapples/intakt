<?php
// usage: SQS_ENDPOINT=host:port php reproduce.php <autoload> [std|fifo]
// Needs an SQS endpoint: LocalStack for std (accepts an expired receipt handle, like AWS), ElasticMQ for fifo (refuses it, like AWS).
// Worker A fetches one message and buffers others with visibility_timeout=2. The timeout ends, worker B receives
// all messages for 60 s, then A resets its connection (what a worker does when it stops). Worker C polls:
// every message it gets is one that B still holds.
require $argv[1];

use AsyncAws\Sqs\SqsClient;
use Symfony\Component\Messenger\Bridge\AmazonSqs\Transport\Connection;

$fifo = 'fifo' === ($argv[2] ?? 'std');
$endpoint = getenv('SQS_ENDPOINT') ?: 'localhost:4566';
$queue = 'reset-'.bin2hex(random_bytes(4)).($fifo ? '.fifo' : '');
$sqs = new SqsClient(['endpoint' => 'http://'.$endpoint, 'region' => 'eu-west-1', 'accessKeyId' => 'x', 'accessKeySecret' => 'x']);
$url = $sqs->createQueue(['QueueName' => $queue, 'Attributes' => $fifo ? ['FifoQueue' => 'true'] : []])->getQueueUrl();
$receive = function (int $polls) use ($sqs, $url): array {
    $ids = [];
    while ($polls--) {
        foreach ($sqs->receiveMessage(['QueueUrl' => $url, 'MaxNumberOfMessages' => 10, 'VisibilityTimeout' => 60, 'WaitTimeSeconds' => 1])->getMessages() as $m) {
            $ids[] = $m->getMessageId();
        }
    }

    return $ids;
};

$a = Connection::fromDsn("sqs://x:x@$endpoint/$queue?sslmode=disable&auto_setup=false&wait_time=1&visibility_timeout=2");
for ($i = 1; $i <= 5; ++$i) {
    $a->send("m$i", []);
}
$got = $a->get();
$buffered = count((new ReflectionProperty($a, 'buffer'))->getValue($a));
sleep(3);
$b = $receive(2);
$error = 'nothing thrown';
if (!getenv('NO_RESET')) {
    try {
        $a->reset();
        gc_collect_cycles();
    } catch (Throwable $e) {
        $error = $e::class.': '.substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 160);
    }
}
$c = $receive(2);
printf("%s: A got %d, buffered %d; B holds %d; after A's reset() C received %d of those; %s\n", $fifo ? 'fifo' : 'std', $got ? 1 : 0, $buffered, count($b), count(array_intersect($c, $b)), $error);
