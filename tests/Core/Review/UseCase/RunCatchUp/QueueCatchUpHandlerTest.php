<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunCatchUp;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Intakt\Core\Platform\Infrastructure\AsyncQueuedMessages;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpSchedule;
use Intakt\Core\Review\UseCase\RunCatchUp\QueueCatchUp;
use Intakt\Core\Review\UseCase\RunCatchUp\QueueCatchUpHandler;
use Intakt\Core\Review\UseCase\RunCatchUp\RunCatchUp;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Platform\DoctrineAsyncQueue;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\RecurringMessage;

#[Group('persistence')]
#[CoversClass(QueueCatchUpHandler::class)]
#[CoversClass(CatchUpSchedule::class)]
#[UsesClass(QueueCatchUp::class)]
#[UsesClass(RunCatchUp::class)]
#[UsesClass(AsyncQueuedMessages::class)]
#[UsesClass(SchedulesAcrossRestarts::class)]
final class QueueCatchUpHandlerTest extends KernelTestCase
{
    use DoctrineAsyncQueue;

    // Dispatched on the application's bus, because only its routing keeps a review of up to an hour out of the scheduler's process.
    public function testACatchUpIsQueuedForTheWorkersAndNotRunInTheSchedulersProcess(): void
    {
        $this->tick();

        self::assertEquals([new RunCatchUp()], array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), array_values([...$this->async()->all()])));
    }

    public function testACatchUpThatWaitsOrThatAWorkerRunsGetsNoSecondOne(): void
    {
        $this->tick();
        $this->tick();
        // Taken and not settled, because that is how the queue holds a message whose review still runs.
        self::assertCount(1, [...$this->async()->get()]);
        $this->tick();

        self::assertSame(1, $this->rowsInTheQueue());
    }

    // It names the class in its text, because only then does the queue's search find the row and leave the decision to the message's type.
    public function testAnotherMessageInTheQueueDoesNotHoldTheCatchUpBack(): void
    {
        $this->async()->send(new Envelope(new DecideRound('RunCatchUp')));

        $this->tick();

        self::assertSame(2, $this->rowsInTheQueue());
    }

    public function testTheCatchUpIsQueuedEveryMinuteByTheImagesSchedulerProcess(): void
    {
        $messages = new CatchUpSchedule(new SchedulesAcrossRestarts(new ArrayAdapter()))->getSchedule()->getRecurringMessages();

        self::assertEquals([RecurringMessage::every('1 minute', new QueueCatchUp())->getTrigger()], array_map(static fn (RecurringMessage $message): object => $message->getTrigger(), $messages));
        self::assertMatchesRegularExpression('/messenger:consume [^\n]*\bscheduler_catch_up\b[^\n]* scheduler_watcher\b/', (string) file_get_contents(dirname(__DIR__, 5).'/docker/entrypoint.sh'));
    }

    protected function setUp(): void
    {
        $this->useTheDoctrineQueue();
        EmptyDatabase::in(self::getContainer());
        $this->async()->setup();
    }

    protected function tearDown(): void
    {
        $this->restoreTheConfiguredQueue();
        parent::tearDown();
    }

    private function tick(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new QueueCatchUp());
    }

    private function rowsInTheQueue(): int
    {
        $rows = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages');
        self::assertIsNumeric($rows);

        return (int) $rows;
    }
}
