Repository: symfony/symfony. Template: Bug Report (label `Bug`).

Title: [Messenger][Doctrine] A worker that stops in the middle of a batch fetched with `--fetch-size` hides the rest of it until `redeliver_timeout`

### Symfony version(s) affected

8.1.0 and later (`--fetch-size` is new in 8.1). Reproduced with `symfony/messenger` and `symfony/doctrine-messenger` v8.2.0 and on `8.3.x-dev` (`symfony/messenger` 367e431b50), `doctrine/dbal` 4.6.0, SQLite through `pdo_sqlite`, PHP 8.5.12.

### Description

With `--fetch-size=N`, the Doctrine transport's `Connection::get()` sets `delivered_at` on the whole batch in one statement. When the worker stops before it reaches the rest of the batch (here `--limit`), the messages it never handed out keep their `delivered_at`, so no worker gets them until `redeliver_timeout` has passed (one hour by default). Since #67993 the worker also stops their keepalive when it stops.

In 8.2, `--fetch-size` defaults to `--concurrency`, so a worker started with `--concurrency` fetches a batch the same way. The reproduction below drives the serial `Worker` only; I did not run the parallel execution strategy that `--concurrency` installs.

`--fetch-size` is documented as a performance option (fewer round trips). Neither the command help nor the documentation says that it can delay messages, and #63662, which added it, does not discuss it.

### How to reproduce

```php
use Doctrine\DBAL\DriverManager;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;

final class Ping
{
    public function __construct(public readonly int $number)
    {
    }
}

$dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$transport = new DoctrineTransport(new Connection(['redeliver_timeout' => 3600], $dbal), new PhpSerializer());
$transport->send(new Envelope(new Ping(1)));
$transport->send(new Envelope(new Ping(2)));

$handled = [];
$bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
    Ping::class => [static function (Ping $ping) use (&$handled): void { $handled[] = $ping->number; }],
]))]);
$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));

(new Worker(['async' => $transport], $bus, $dispatcher))->run(['sleep' => 0, 'fetch_size' => 2]);

echo 'The stopped worker handled: '.implode(', ', $handled).PHP_EOL;

// The next worker starts at once, as a supervisor restarts the stopped one.
$next = iterator_to_array($transport->get(), false);
echo [] === $next ? 'The next worker got nothing.'.PHP_EOL : 'The next worker got message '.$next[0]->getMessage()->number.'.'.PHP_EOL;
```

Actual output:

```
The stopped worker handled: 1
The next worker got nothing.
```

Expected output:

```
The stopped worker handled: 1
The next worker got message 2.
```

### Possible Solution

A fetched message the worker never started handling is made available again when the worker stops (for example a release on `close()` or when `Worker::run()` ends). The change looks small for the Doctrine transport, but any fix must meet these constraints:

- It must never reset a delivery that another worker holds, even after a late keepalive. Today `keepalive()` overwrites `delivered_at` with no condition, so a late keepalive from the first worker after a second worker took the message over would let a release match and reset the second worker's delivery, and a third worker could then handle the message at the same time.
- It must not bring back early a message whose handling ended `Worker::run()` with an exception: that message stays hidden until `redeliver_timeout`, as today, so a message that crashes the worker does not come back at once.
- A hard kill (no `close()` and no end of `run()`) still leaves the batch to `redeliver_timeout`; only a worker that stops normally can release what it did not reach.

Redis and Amazon SQS may keep unreached messages hidden the same way; I did not check them.

### Additional Context

Related: #63662 (added `--fetch-size` in 8.1), #63650 (added `--concurrency` in 8.2), #67993 (keepalive for the waiting messages of a batch), #64128 and #67556 (`--fetch-size` validation). #68307 (closed without merging) and #68358 (open, a feature for 8.3: an opt-in `ReleasableReceiverInterface::release(Envelope)`) propose a change; this issue records the bug itself for the maintained branches.
