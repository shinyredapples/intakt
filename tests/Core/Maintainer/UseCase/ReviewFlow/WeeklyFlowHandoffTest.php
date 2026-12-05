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
use Intakt\Core\Maintainer\Domain\QueuedReviewWeek;
use Intakt\Core\Maintainer\Infrastructure\FlowReviewAgent;
use Intakt\Core\Maintainer\Infrastructure\FlowReviewPrompt;
use Intakt\Core\Maintainer\Infrastructure\QueuedReviewWeeks;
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
use Intakt\Tests\Support\PinnableClock;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;

#[CoversClass(ReviewFlowDueHandler::class)]
#[CoversClass(QueuedReviewWeeks::class)]
#[UsesClass(QueuedReviewWeek::class)]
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
    private QueueThatCanFail $async;

    /**
     * @var list<string>
     */
    private array $sent = [];

    public function testADueWeeklyTickReceivedOnTheSchedulerConsumerLandsOnTheAsyncTransport(): void
    {
        $this->consumeTheMondayTick();

        self::assertEquals([new ReviewFlow('alpha')], $this->queued());
        self::assertSame([], $this->sent);
    }

    public function testTheHourlyChecksOfOneWeekQueueItsReviewOnce(): void
    {
        $consumer = $this->consumer(new ArrayAdapter(), new LockFactory(new InMemoryStore()), '2026-12-07 05:59:00 UTC');

        foreach (['2026-12-07 06:00', '2026-12-07 07:00', '2026-12-10 12:00', '2026-12-14 05:00'] as $hour) {
            $this->check($consumer, $hour);
        }
        $this->check($consumer, '2026-12-14 06:00');

        self::assertEquals([new ReviewFlow('alpha'), new ReviewFlow('alpha')], $this->queued());
    }

    // On a real Worker, because the scheduler consumer catches the handler's failure and saves its checkpoint anyway, which is how an install lost the week.
    public function testAQueueThatFailsAtOneCheckGetsTheWeeksReviewAtTheNextCheck(): void
    {
        $this->async->down = true;
        $consumer = $this->consumer(new ArrayAdapter(), new LockFactory(new InMemoryStore()), '2026-12-07 05:59:00 UTC');

        $this->checkOnAWorker($consumer, '2026-12-07 06:00');
        self::assertSame([], $this->queued());
        self::assertLoggedError('critical', 'Error thrown while handling message Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlowDue. Removing from transport after 0 retries. Error: "Handling "Intakt\Core\Maintainer\UseCase\ReviewFlow\ReviewFlowDue" failed: The queue is down."');
        $this->async->down = false;
        $this->checkOnAWorker($consumer, '2026-12-07 07:00');

        self::assertEquals([new ReviewFlow('alpha')], $this->queued());
    }

    public function testACheckAfterARestartThatClearedTheScheduleStateQueuesTheWeekOnlyIfItIsNotQueuedYet(): void
    {
        $state = new ArrayAdapter();
        $locks = new LockFactory(new InMemoryStore());
        $this->check($this->consumer($state, $locks, '2026-12-07 05:59:00 UTC'), '2026-12-07 06:00');
        $state->clear();
        $this->check($this->consumer($state, $locks, '2026-12-07 06:30:00 UTC'), '2026-12-07 07:00');
        self::assertCount(1, $this->queued());
        $state->clear();
        $this->check($this->consumer($state, $locks, '2026-12-14 06:30:00 UTC'), '2026-12-14 07:00');

        self::assertCount(2, $this->queued());
    }

    public function testADueTickReachesTheScriptedSessionThroughTheAsyncTransportAndSettlesOneSessionInTheSqliteLedger(): void
    {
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
        $this->async = new QueueThatCanFail();
        $container->set('messenger.transport.async', $this->async);
        $manager = $this->manager();
        $tool = new SchemaTool($manager);
        $tool->dropDatabase();
        $tool->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $work = self::createStub(WorkSource::class);
        $work->method('openWork')->willReturn(new OpenWork([new OpenTask(1, 'Task 1', TaskPriority::Normal, [])], []));
        $container->set(WorkSource::class, $work);
        $container->set(ParkedQuestions::class, self::createStub(ParkedQuestions::class));
        $container->set(LatestRoundStatus::class, self::createStub(LatestRoundStatus::class));
    }

    // Dispatched with a ReceivedStamp, because `messenger:consume scheduler_maintainer` dispatches each yielded message that way and Messenger then routes it nowhere.
    private function consumeTheMondayTick(): void
    {
        $this->check($this->consumer(new ArrayAdapter(), new LockFactory(new InMemoryStore()), '2026-12-07 05:59:00 UTC'), '2026-12-07 06:00');
    }

    /**
     * @return array{MessageGenerator, MockClock}
     */
    private function consumer(ArrayAdapter $state, LockFactory $locks, string $startedAt): array
    {
        $clock = new MockClock($startedAt);
        $consumer = new MessageGenerator(new MaintainerSchedule(['alpha' => []], $state, $locks), 'maintainer', $clock);
        iterator_to_array($consumer->getMessages(), false);

        return [$consumer, $clock];
    }

    /**
     * @param array{MessageGenerator, MockClock} $consumer
     */
    private function check(array $consumer, string $at): void
    {
        $consumer[1]->modify($at.' UTC');
        $this->pinnedClock()->pinAt($at.' UTC');

        foreach ($consumer[0]->getMessages() as $message) {
            $this->commands()->dispatch(new Envelope($message, [new ReceivedStamp('scheduler_maintainer')]));
        }
    }

    /**
     * @param array{MessageGenerator, MockClock} $consumer
     */
    private function checkOnAWorker(array $consumer, string $at): void
    {
        $consumer[1]->modify($at.' UTC');
        $this->pinnedClock()->pinAt($at.' UTC');
        $events = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $events);
        $events->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $running): void {
            if ($running->isWorkerIdle()) {
                $running->getWorker()->stop();
            }
        });

        new Worker(['scheduler_maintainer' => new SchedulerTransport($consumer[0])], $this->commands(), $events)->run(['sleep' => 0]);
    }

    /**
     * @return list<object>
     */
    private function queued(): array
    {
        return array_values(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->async->getSent()));
    }

    private function pinnedClock(): PinnableClock
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);

        return $clock;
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
