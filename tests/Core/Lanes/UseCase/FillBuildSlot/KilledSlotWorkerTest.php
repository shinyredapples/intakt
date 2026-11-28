<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection as DatabaseConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\TaskBuildEnd;
use Intakt\Core\Build\Contract\TaskBuildOrder;
use Intakt\Core\Build\Contract\TaskBuilds;
use Intakt\Core\Lanes\Domain\BuildSlot;
use Intakt\Core\Lanes\Domain\LaneProject;
use Intakt\Core\Lanes\Domain\PassedOverTask;
use Intakt\Core\Lanes\Domain\PushedTask;
use Intakt\Core\Lanes\Domain\SlotPlace;
use Intakt\Core\Lanes\Domain\SlotTask;
use Intakt\Core\Lanes\Domain\SlotTransition;
use Intakt\Core\Lanes\Infrastructure\BuildSlotStateMachine;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\BuildSlots;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\SlotBuilds;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Workflow\WorkflowInterface;

// A real Messenger worker on the Doctrine queue in a forked process that is killed in the middle of its build, because only a process that dies leaves its message taken and unacknowledged, its slot row at building and its file lock gone, as a killed consumer does.
#[Group('persistence')]
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(BuildSlots::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(SlotBuilds::class)]
#[UsesClass(BuildSlot::class)]
#[UsesClass(PassedOverTask::class)]
#[UsesClass(PushedTask::class)]
#[UsesClass(SlotTask::class)]
#[UsesClass(LaneProject::class)]
#[UsesClass(SlotPlace::class)]
#[UsesClass(SlotTransition::class)]
#[UsesClass(BuildSlotStateMachine::class)]
#[UsesClass(TaskBuildEnd::class)]
#[UsesClass(TaskBuildOrder::class)]
#[UsesClass(Task::class)]
#[UsesClass(WorkPick::class)]
final class KilledSlotWorkerTest extends KernelTestCase
{
    // As config/packages/messenger.yaml sets it for the async transport, so the message is handed out again only once a killed worker's hold has run out.
    private const int REDELIVER_TIMEOUT = 5400;

    private const string QUEUE = 'lanes';

    private string $folder = '';

    private ?LockFactory $locks = null;

    public function testAFillWhoseConsumerWasKilledMidBuildIsHandedOutAgainAndResumesItsSlotWhileTheOtherSlotStaysAsItWas(): void
    {
        $this->slotTwoBuildingTask8UnderALiveWorker();
        $queue = $this->queueOn($this->connection());
        $queue->setup();
        $queue->send(new Envelope(new FillBuildSlot(1, $this->lane())));

        self::assertSame(SIGKILL, $this->signalThatEndedAConsumerKilledInItsBuild(), 'The consumer reached the build and was killed there.');
        self::assertSame([[1, 'building', 7], [2, 'building', 8]], $this->slotRows());
        self::assertSame([], [...$this->queueOn($this->connection())->get()], 'The killed consumer\'s message is not handed out before the redeliver timeout.');

        $this->letTheRedeliverTimeoutPass();
        $resumed = [];
        $continued = [];
        $this->consumeOne($queue, $this->resumingHandler($resumed, $continued));

        self::assertSame([7], $resumed, 'The redelivered fill built the task the row names, without asking the work source.');
        self::assertSame([[1, 'free', null], [2, 'building', 8]], $this->slotRows());
        self::assertCount(1, $continued, 'The resumed slot queued its next fill.');
        self::assertSame(0, $this->messagesIn(self::QUEUE), 'The redelivered message was acknowledged.');
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-killed-slot-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir($this->folder.'/locks');
        $tool = new SchemaTool($this->manager());
        $tool->dropDatabase();
        $tool->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        parent::tearDown();
    }

    private function slotTwoBuildingTask8UnderALiveWorker(): void
    {
        $slots = $this->slotsOn($this->registry());
        $two = $slots->numbered(2);
        self::assertTrue($slots->take($two, new SlotTask($this->lane(), 8)));
        $slots->move($two, SlotTransition::Start);
        // Not released when the lock object goes, because slot 2's worker is alive for the whole test and the forked consumer must find the lock held.
        self::assertTrue($this->locks()->createLock(
            'lanes-build-slot-2',
            ttl: null,
            autoRelease: false,
        )->acquire());
    }

    private function registry(): ManagerRegistry
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        return $registry;
    }

    private function slotsOn(ManagerRegistry $registry): BuildSlots
    {
        return new BuildSlots($registry, $this->machine());
    }

    private function machine(): WorkflowInterface
    {
        $machine = self::getContainer()->get('state_machine.build_slot');
        self::assertInstanceOf(WorkflowInterface::class, $machine);

        return $machine;
    }

    private function locks(): LockFactory
    {
        return $this->locks ??= new LockFactory(new FlockStore($this->folder.'/locks'));
    }

    private function connection(): DatabaseConnection
    {
        return $this->manager()->getConnection();
    }

    private function queueOn(DatabaseConnection $connection): DoctrineTransport
    {
        return new DoctrineTransport(new Connection(['queue_name' => self::QUEUE, 'redeliver_timeout' => self::REDELIVER_TIMEOUT, 'auto_setup' => false], $connection), new PhpSerializer());
    }

    private function lane(): LaneProject
    {
        return new LaneProject('alpha', 'https://example.test/alpha.git', 'intakt-job/alpha:build');
    }

    // A forked process on a connection of its own, as BootResultsTest's killed worker, because the parent's connection must stay usable after the child dies.
    private function signalThatEndedAConsumerKilledInItsBuild(): int
    {
        $params = $this->connection()->getParams();
        $configuration = $this->manager()->getConfiguration();
        $machine = $this->machine();
        $consumer = pcntl_fork();
        self::assertNotSame(-1, $consumer);

        if (0 === $consumer) {
            try {
                $own = new EntityManager(DriverManager::getConnection($params), $configuration);
                $registry = self::createStub(ManagerRegistry::class);
                $registry->method('getManagerForClass')->willReturn($own);
                $dying = self::createStub(TaskBuilds::class);
                $dying->method('build')->willReturnCallback(static function (): TaskBuildEnd {
                    posix_kill(posix_getpid(), SIGKILL);

                    return TaskBuildEnd::pushed();
                });
                $handler = new FillBuildSlotHandler(new BuildSlots($registry, $machine), $this->workSourceOf(7), new SlotBuilds($dying, new Filesystem(), $this->folder.'/clones'), self::createStub(MessageBusInterface::class), $this->locks(), new NullLogger());
                $this->consumeOne($this->queueOn($own->getConnection()), $handler);
            } finally {
                // Ended by another signal, because a consumer that missed the build must neither pass as killed there nor run the rest of the tests.
                posix_kill(posix_getpid(), SIGTERM);
            }
        }

        $status = 0;
        pcntl_waitpid($consumer, $status);
        self::assertIsInt($status);

        return pcntl_wifsignaled($status) ? (int) pcntl_wtermsig($status) : 0;
    }

    private function workSourceOf(int $task): WorkSource
    {
        $work = self::createStub(WorkSource::class);
        $work->method('nextWork')->willReturnCallback(static fn (string $project, WorkerState $worker, int ...$passedOver): WorkPick => in_array($task, $passedOver, true) ? WorkPick::nothing(NothingPicked::NoTaskReady) : WorkPick::picked(new Task($task, 'Task '.$task, null)));

        return $work;
    }

    /**
     * @return list<array{int, string, ?int}>
     */
    private function slotRows(): array
    {
        $this->manager()->clear();

        return array_map(static function (array $row): array {
            self::assertIsNumeric($row['number']);
            self::assertIsString($row['place']);

            return [(int) $row['number'], $row['place'], is_numeric($row['task']) ? (int) $row['task'] : null];
        }, $this->connection()->fetchAllAssociative('SELECT number, place, task FROM lanes_build_slot ORDER BY number'));
    }

    // Moved back past the timeout instead of waiting an hour and a half, as the queue's clock would see it then.
    private function letTheRedeliverTimeoutPass(): void
    {
        $delivered = $this->connection()->fetchOne('SELECT delivered_at FROM messenger_messages WHERE queue_name = ?', [self::QUEUE]);
        self::assertIsString($delivered, 'The killed consumer took the message.');
        $taken = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $delivered, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $taken);
        $past = $taken->sub(new DateInterval('PT'.(self::REDELIVER_TIMEOUT + 1).'S'));
        $this->connection()->executeStatement('UPDATE messenger_messages SET delivered_at = ? WHERE queue_name = ?', [$past->format('Y-m-d H:i:s'), self::QUEUE]);
    }

    /**
     * @param list<int>    $resumed
     * @param list<object> $continued
     */
    private function resumingHandler(array &$resumed, array &$continued): FillBuildSlotHandler
    {
        $builds = self::createStub(TaskBuilds::class);
        $builds->method('build')->willReturnCallback(static function (TaskBuildOrder $order) use (&$resumed): TaskBuildEnd {
            $resumed[] = $order->task;

            return TaskBuildEnd::pushed();
        });
        $work = self::createStub(WorkSource::class);
        $work->method('nextWork')->willReturnCallback(static fn (): WorkPick => self::fail('the work source was asked although the slot holds a task'));
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message) use (&$continued): Envelope {
            $continued[] = $message;

            return new Envelope($message);
        });

        return new FillBuildSlotHandler($this->slotsOn($this->registry()), $work, new SlotBuilds($builds, new Filesystem(), $this->folder.'/clones'), $bus, $this->locks(), new NullLogger());
    }

    // Stopped after one message, or after ten seconds when none comes, so a missing message fails the test instead of hanging it.
    private function consumeOne(DoctrineTransport $queue, FillBuildSlotHandler $handler): void
    {
        $events = new EventDispatcher();
        $events->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([FillBuildSlot::class => [$handler]]))]);
        new Worker([self::QUEUE => $queue], $bus, $events)->run(['sleep' => 100_000, 'time_limit' => 10]);
    }

    private function messagesIn(string $queue): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queue]);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry()->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }
}
