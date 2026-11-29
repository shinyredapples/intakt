<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Ai\Contract\ListedAccounts;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Domain\Health;
use Intakt\Core\Dashboard\Domain\HealthPiece;
use Intakt\Core\Dashboard\Domain\PieceState;
use Intakt\Core\Dashboard\Infrastructure\AccountLoginPieces;
use Intakt\Core\Dashboard\Infrastructure\HealthObservations;
use Intakt\Core\Dashboard\Infrastructure\HealthReading;
use Intakt\Core\Dashboard\Infrastructure\HealthSince;
use Intakt\Core\Dashboard\Infrastructure\HealthWorkerUpdates;
use Intakt\Core\Dashboard\Infrastructure\LiveHealth;
use Intakt\Core\Dashboard\Infrastructure\MercureLiveUpdates;
use Intakt\Core\Dashboard\Infrastructure\RememberedForgeVerdict;
use Intakt\Core\Dashboard\UseCase\ShowHealth\ShowHealthController;
use Intakt\Plugin\GitHubForge\Contract\ForgeConnection;
use Intakt\Plugin\GitHubForge\Contract\ForgeConnectionVerdict;
use Intakt\Tests\Core\Server\RecordedAdminApi;
use Intakt\Tests\Journeys\Support\StreamedPage;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use stdClass;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;

#[CoversClass(HealthWorkerUpdates::class)]
#[CoversClass(LiveHealth::class)]
#[UsesClass(ShowHealthController::class)]
#[UsesClass(HealthReading::class)]
#[UsesClass(HealthSince::class)]
#[UsesClass(HealthObservations::class)]
#[UsesClass(AccountLoginPieces::class)]
#[UsesClass(Health::class)]
#[UsesClass(HealthPiece::class)]
#[UsesClass(PieceState::class)]
#[UsesClass(RememberedForgeVerdict::class)]
#[UsesClass(ForgeConnectionVerdict::class)]
#[UsesClass(MercureLiveUpdates::class)]
#[UsesClass(LiveEvent::class)]
#[UsesClass(StreamedPage::class)]
final class HealthPageLiveUpdatesTest extends DashboardPageTestCase
{
    use DownloadedScriptStandIns;

    private const string WATCHER = 'scheduler_watcher';

    private ?string $secretBefore = null;

    // Set by the test whose hub is configured but cannot be reached.
    private bool $unreachable = false;

    private BufferingLogger $hubLog;

    /**
     * @var list<Update>
     */
    private array $published = [];

    public function testAHubThatTurnedUnhealthyAfterThePageLoadedShowsBrokenThroughTheSchedulersPush(): void
    {
        $page = $this->browser->request('GET', '/projects/health');
        self::assertCount(0, $page->filter('.hrow.broken'));
        $this->server = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();

        $this->afterAMessageOf(self::WATCHER);

        $shown = new StreamedPage()->afterTopic(DashboardTopics::SHELL, $this->healthUpdates(), $page);
        self::assertStringContainsString('the hub reports unhealthy', $shown->filter('.hrow.broken')->text());
        self::assertSame('Health 1 broken', $shown->filter('.subtabs a[aria-current=page]')->text());
    }

    public function testAMessageOfAReviewWorkerPushesNoHealth(): void
    {
        $this->afterAMessageOf('async');

        self::assertSame([], $this->healthUpdates());
    }

    public function testATickThatFailedPushesTheHealthToo(): void
    {
        $this->dispatcher()->dispatch(new WorkerMessageFailedEvent(new Envelope(new stdClass()), self::WATCHER, new RuntimeException('forge down')));

        self::assertCount(1, $this->healthUpdates());
        // Expected because Messenger's own listener logs every failed message.
        self::assertLoggedError('critical', 'Error thrown while handling message stdClass. Removing from transport after 0 retries. Error: "forge down"');
    }

    public function testASecondTickWithinTheMinutePushesNothingMore(): void
    {
        $this->afterAMessageOf(self::WATCHER);
        $this->afterAMessageOf('scheduler_retention');

        self::assertCount(1, $this->healthUpdates());
    }

    public function testAConsumerThatFindsThePushLockHeldPushesNothing(): void
    {
        $locks = self::getContainer()->get(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $locks);
        $held = $locks->createLock('dashboard.health-push');
        $held->acquire();

        $this->afterAMessageOf(self::WATCHER);
        $held->release();

        self::assertSame([], $this->healthUpdates());
    }

    // With no project watched the watcher's schedule is empty and retention runs every ten minutes, so only the idle consumer's loop pushes each minute.
    public function testAnIdleSchedulerConsumerPushesTheHealthWithoutAnyTick(): void
    {
        $this->whileIdle('scheduler_watcher', 'scheduler_retention');

        self::assertCount(1, $this->healthUpdates());
    }

    public function testAnIdleReviewWorkerPushesNoHealth(): void
    {
        $this->whileIdle('async');

        self::assertSame([], $this->healthUpdates());
    }

    public function testAConfiguredHubThatCannotBeReachedLeavesThePageAndTheTickWorking(): void
    {
        $this->unreachable = true;

        $page = $this->browser->request('GET', '/projects/health');
        $this->afterAMessageOf(self::WATCHER);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('turbo-mercure-stream-source'));
        self::assertCount(4, $page->filter('.hrow'));
        self::assertSame(['A live dashboard update was not published.'], array_column($this->hubLog->cleanLogs(), 1));
    }

    #[Override]
    protected function setUp(): void
    {
        $before = $_SERVER['MERCURE_JWT_SECRET'] ?? null;
        $this->secretBefore = is_string($before) ? $before : null;
        // A fresh random key, because a committed one would be a secret; the page only signs a listener's token with it.
        $_SERVER['MERCURE_JWT_SECRET'] = $_ENV['MERCURE_JWT_SECRET'] = bin2hex(random_bytes(16));
        parent::setUp();
        // One kernel for the whole test, because the page and the pushed update read the same server status.
        $this->browser->disableReboot();
        $hub = new MockHub('http://localhost/.well-known/mercure', new StaticTokenProvider('token'), function (Update $update): string {
            if ($this->unreachable) {
                throw new RuntimeException('Connection refused by the hub.');
            }

            $this->published[] = $update;

            return 'id-'.count($this->published);
        });
        $this->hubLog = new BufferingLogger();
        self::getContainer()->set(LiveUpdates::class, new MercureLiveUpdates($hub, $this->hubLog));
        $forge = self::createStub(ForgeConnection::class);
        $forge->method('run')->willReturn(ForgeConnectionVerdict::withoutAnApp());
        self::getContainer()->set(ForgeConnection::class, $forge);
        $accounts = self::createStub(ListedAccounts::class);
        $accounts->method('of')->willReturn([]);
        self::getContainer()->set(ListedAccounts::class, $accounts);
        $this->givenTheDownloadedScriptsExist();
    }

    #[Override]
    protected function tearDown(): void
    {
        $secret = $this->secretBefore ?? '';
        $_SERVER['MERCURE_JWT_SECRET'] = $_ENV['MERCURE_JWT_SECRET'] = $secret;
        $this->removeTheStandIns();
        parent::tearDown();
    }

    private function afterAMessageOf(string $receiver): void
    {
        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent(new Envelope(new stdClass()), $receiver));
    }

    private function whileIdle(string ...$receivers): void
    {
        $worker = new Worker(array_fill_keys($receivers, self::createStub(ReceiverInterface::class)), self::createStub(MessageBusInterface::class));

        $this->dispatcher()->dispatch(new WorkerRunningEvent($worker, true));
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    /**
     * @return list<Update>
     */
    private function healthUpdates(): array
    {
        return array_values(array_filter(
            $this->published,
            static fn (Update $update): bool => [DashboardTopics::SHELL] === $update->getTopics() && str_contains($update->getData(), 'target="health-pieces"'),
        ));
    }
}
