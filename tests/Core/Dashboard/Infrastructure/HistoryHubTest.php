<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Infrastructure\LiveHistoryRows;
use Intakt\Core\Dashboard\Infrastructure\MercureLiveUpdates;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Tests\Support\WorkerPorts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// Against the real built-in hub, because replaying what came after an id is the hub's behavior and a double would only repeat what the test assumes.
#[Group('hub')]
#[CoversClass(LiveHistoryRows::class)]
#[UsesClass(MercureLiveUpdates::class)]
#[UsesClass(LiveEvent::class)]
final class HistoryHubTest extends TestCase
{
    private const string SECRET = 'a-test-key-that-is-at-least-thirty-two-bytes-long';

    private const int SECONDS_TO_WAIT = 10;

    private ?Process $hub = null;

    private ?string $storage = null;

    private string $url;

    private string $issuer;

    private HttpClientInterface $client;

    private MercureLiveUpdates $updates;

    public function testAHistoryPageThatSubscribesWithTheIdOfTheNewestEventItReadReceivesTheRowsPublishedAfterIt(): void
    {
        $read = $this->recorded();
        $this->publishRow($read, 'read with the page');
        $this->publishRow($this->recorded(), 'stored after the read');

        $data = $this->dataOfTheFirstEventAfter(LiveHistoryRows::hubIdOf($read));

        self::assertSame('stored after the read', $data);
    }

    protected function setUp(): void
    {
        $this->startTheHub();
        $this->client = HttpClient::create();
        $this->updates = new MercureLiveUpdates(new Hub($this->url, new StaticTokenProvider($this->token(Grant::ACTION_PUBLISH)), httpClient: $this->client), new BufferingLogger());
    }

    protected function tearDown(): void
    {
        $this->hub?->stop(5);

        if (null !== $this->storage) {
            new Filesystem()->remove($this->storage);
        }
    }

    private function recorded(): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::OwnerAsked, '{}'), new DateTimeImmutable('2026-11-28 12:00:00'));
    }

    private function publishRow(RecordedEvent $recorded, string $data): void
    {
        self::assertTrue($this->updates->publish(new LiveEvent(DashboardTopics::HISTORY, $data, LiveHistoryRows::hubIdOf($recorded))));
    }

    // In the address with the protocol 1.0 name, because the History page's stream source and the connection controller ask that way, and the hub ignores lastEventID.
    private function dataOfTheFirstEventAfter(string $lastEventId): string
    {
        $response = $this->client->request('GET', $this->url, [
            'query' => ['match' => DashboardTopics::HISTORY, 'last_event_id' => $lastEventId],
            'headers' => ['Authorization' => 'Bearer '.$this->token(Grant::ACTION_SUBSCRIBE)],
            'timeout' => self::SECONDS_TO_WAIT,
        ]);
        $buffer = '';

        foreach ($this->client->stream($response, self::SECONDS_TO_WAIT) as $chunk) {
            $buffer .= $chunk->getContent();
            if (1 === preg_match('/^data: (.*)$/m', $buffer, $found)) {
                return $found[1];
            }
        }

        self::fail('The hub replayed no row.');
    }

    private function startTheHub(): void
    {
        $frankenphp = new ExecutableFinder()->find('frankenphp');

        if (null === $frankenphp) {
            self::markTestSkipped('The hub tests need the frankenphp binary, see docs/architecture/requirements.md.');
        }

        $ports = WorkerPorts::ofThisWorker();
        $port = $ports->next();
        $admin = 'localhost:'.$ports->next();
        $this->storage = sys_get_temp_dir().'/intakt-hub-'.bin2hex(random_bytes(6));
        mkdir($this->storage);
        $this->issuer = 'http://localhost:'.$port;
        $this->url = $this->issuer.'/.well-known/mercure';
        $this->hub = new Process([$frankenphp, 'run', '--config', 'Caddyfile', '--adapter', 'caddyfile'], dirname(__DIR__, 4), [
            'SERVER_PORT' => (string) $port,
            'CADDY_ADMIN' => $admin,
            'MERCURE_JWT_SECRET' => self::SECRET,
            'MERCURE_JWT_ISSUER' => $this->issuer,
            'MERCURE_BOLT_PATH' => $this->storage.'/hub.db',
        ]);
        $this->hub->start();
        $this->waitForTheHub($this->hub, $port);
    }

    private function waitForTheHub(Process $hub, int $port): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $port, $code, $message, 0.2);

            if (false !== $connection) {
                fclose($connection);

                return;
            }

            usleep(100_000);
        }

        self::fail('The hub did not start: '.$hub->getErrorOutput());
    }

    private function token(string $action): string
    {
        return new LcobucciFactory(self::SECRET)->create([new Grant([$action], [DashboardTopics::HISTORY])], ['iss' => $this->issuer, 'sub' => 'test', 'client_id' => 'test', 'aud' => $this->url]);
    }
}
