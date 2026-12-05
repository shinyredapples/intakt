<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\ReviewFlow;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Maintainer\Infrastructure\FlowReviewAgent;
use Intakt\Core\Maintainer\Infrastructure\FlowReviewPrompt;
use Intakt\Core\Maintainer\UseCase\ReviewFlow\MaintainerSchedule;
use Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlow;
use Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlowDue;
use Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlowDueHandler;
use Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlowHandler;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiFlowReviewVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Plugin\Vendor\Contract\FlowReviewVendor;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Core\Ai\Infrastructure\NoCooldowns;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;

#[CoversClass(ReviewFlowDueHandler::class)]
#[UsesClass(ReviewFlowDue::class)]
#[UsesClass(ReviewFlow::class)]
#[UsesClass(MaintainerSchedule::class)]
#[UsesClass(ReviewFlowHandler::class)]
#[UsesClass(SymfonyAiFlowReviewVendor::class)]
#[UsesClass(FlowReviewAgent::class)]
#[UsesClass(FlowReviewPrompt::class)]
#[Group('persistence')]
final class WeeklyFlowHandoffTest extends KernelTestCase
{
    private InMemoryTransport $async;

    /**
     * @var list<string>
     */
    private array $sent = [];

    public function testADueWeeklyTickReceivedOnTheSchedulerConsumerLandsOnTheAsyncTransport(): void
    {
        $this->consumeTheMondayTick();

        self::assertEquals([new ReviewFlow('alpha')], array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->async->getSent()));
        self::assertSame([], $this->sent);
    }

    public function testADueTickReachesTheScriptedSessionThroughTheAsyncTransportAndSettlesOneSessionInTheSqliteLedger(): void
    {
        $manager = $this->manager();
        $tool = new SchemaTool($manager);
        $tool->dropDatabase();
        $tool->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        self::getContainer()->set(FlowReviewVendor::class, $this->scriptedVendor($ledger));

        $this->consumeTheMondayTick();
        foreach ($this->async->getSent() as $queued) {
            $this->commands()->dispatch($queued->with(new ReceivedStamp('async')));
        }

        $usage = array_map(static function (RecordedEvent $recorded): array {
            $row = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($row);

            return [$row['phase'] ?? null, $row['project'] ?? null];
        }, [...$ledger->readOfKind(LedgerEventKind::UsageRecorded)]);
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('Flow report of project alpha:', $this->sent[0]);
        self::assertSame([['started', 'alpha'], ['settled', null]], $usage);
        self::assertLoggedError('info', 'The weekly flow review of project alpha returned 1 findings.');
    }

    protected function setUp(): void
    {
        $this->sent = [];
        $container = self::getContainer();
        $this->async = new InMemoryTransport();
        $container->set('messenger.transport.async', $this->async);
        $work = self::createStub(WorkSource::class);
        $work->method('openWork')->willReturn(new OpenWork([new OpenTask(1, 'Task 1', TaskPriority::Normal, [])], []));
        $container->set(WorkSource::class, $work);
        $container->set(ParkedQuestions::class, self::createStub(ParkedQuestions::class));
        $container->set(LatestRoundStatus::class, self::createStub(LatestRoundStatus::class));
    }

    // Dispatched with a ReceivedStamp, because `messenger:consume scheduler_maintainer` dispatches each yielded message that way and Messenger then routes it nowhere.
    private function consumeTheMondayTick(): void
    {
        $clock = new MockClock('2026-12-07 05:59:00 UTC');
        $consumer = new MessageGenerator(new MaintainerSchedule(['alpha' => []], new ArrayAdapter(), new LockFactory(new InMemoryStore())), 'maintainer', $clock);
        iterator_to_array($consumer->getMessages(), false);
        $clock->modify('+1 minute');

        foreach ($consumer->getMessages() as $message) {
            $this->commands()->dispatch(new Envelope($message, [new ReceivedStamp('scheduler_maintainer')]));
        }
    }

    private function manager(): EntityManagerInterface
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $manager = $registry->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }

    private function scriptedVendor(Ledger $ledger): SymfonyAiFlowReviewVendor
    {
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['standard' => ['provider' => 'anthropic', 'model' => 'middle']]]], []);
        $platform = MockPlatformFactory::createPlatform(function (mixed $model, mixed $input): string {
            $this->sent[] = json_encode($input, JSON_THROW_ON_ERROR);

            return '{"findings":[{"cause":"Task 1 is parked.","change":"Answer it first.","check":"Hand-overs next week."}]}';
        }, eventDispatcher: ScriptedReviewer::in(self::getContainer())->dispatcher);
        $platforms = new ServiceLocator([Provider::Anthropic->value => static fn (): PlatformInterface => $platform]);
        $usage = new UsageLedger($ledger, new MockClock('2026-12-07 06:00:00 UTC'), new NullLogger(), StoredSerializerFactory::create());
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);

        return new SymfonyAiFlowReviewVendor(new TierPlatform($resolver, $platforms, new NoCooldowns(), new NullLogger()), new FlowReviewAgent(new FlowReviewPrompt(new Fence())), $usage, $limit);
    }

    private function commands(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }
}
