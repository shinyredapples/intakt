<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Build\Contract\ParkedQuestions;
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
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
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
final class ReviewFlowDueHandlerTest extends KernelTestCase
{
    private InMemoryTransport $async;

    /**
     * @var list<string>
     */
    private array $sent = [];

    public function testTheDueWeeklyRunIsHandedToTheAsyncTransportAndNotRunOnTheSchedulerConsumer(): void
    {
        $this->consumeTheMondayTick();

        self::assertEquals([new ReviewFlow('alpha')], array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->async->getSent()));
        self::assertSame([], $this->sent);
    }

    public function testADueTickReachesTheScriptedSessionThroughTheQueueWorkerAndChargesTheProject(): void
    {
        $ledger = new InMemoryLedger();
        self::getContainer()->set(FlowReviewVendor::class, $this->scriptedVendor($ledger));

        $this->consumeTheMondayTick();
        foreach ($this->async->getSent() as $queued) {
            $this->commands()->dispatch($queued->with(new ReceivedStamp('async')));
        }

        self::assertCount(1, $this->sent);
        self::assertStringContainsString('Flow report of project alpha:', $this->sent[0]);
        self::assertSame(['started', 'settled'], array_column($ledger->payloads(), 'phase'));
        self::assertSame('alpha', $ledger->payloads()[0]['project']);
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

    // As `messenger:consume scheduler_maintainer` does: each message the schedule yields is dispatched as one the worker received.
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

    private function commands(): MessageBusInterface
    {
        $bus = self::getContainer()->get('command.bus');
        assert($bus instanceof MessageBusInterface);

        return $bus;
    }

    private function scriptedVendor(InMemoryLedger $ledger): SymfonyAiFlowReviewVendor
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
}
