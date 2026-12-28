<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\UseCase\CheckMovedMains;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\HandBack\UseCase\CheckMovedMains\CheckMovedMains;
use Intakt\Core\HandBack\UseCase\CheckMovedMains\MainCheckSchedule;
use Intakt\Core\HandBack\UseCase\CheckMovedMains\QueueMainChecks;
use Intakt\Core\HandBack\UseCase\CheckMovedMains\QueueMainChecksHandler;
use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Intakt\Core\Platform\Infrastructure\AsyncQueuedMessages;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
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
#[CoversClass(QueueMainChecksHandler::class)]
#[CoversClass(MainCheckSchedule::class)]
#[UsesClass(QueueMainChecks::class)]
#[UsesClass(CheckMovedMains::class)]
#[UsesClass(AsyncQueuedMessages::class)]
#[UsesClass(SchedulesAcrossRestarts::class)]
final class QueueMainChecksHandlerTest extends KernelTestCase
{
    use DoctrineAsyncQueue;

    public function testALookIsQueuedForTheWorkersAndNotRunInTheSchedulersProcess(): void
    {
        $this->tick();

        self::assertEquals([new CheckMovedMains()], $this->waiting());
    }

    public function testALookThatWaitsOrThatAWorkerRunsGetsNoSecondOne(): void
    {
        $this->tick();
        $this->tick();
        // Taken and not settled, because that is how the queue holds a message whose check still runs.
        self::assertCount(1, [...$this->async()->get()]);
        $this->tick();

        self::assertSame(1, $this->rowsInTheQueue());
    }

    public function testAnotherMessageInTheQueueDoesNotHoldTheLookBack(): void
    {
        $this->async()->send(new Envelope(new DecideRound('CheckMovedMains')));

        $this->tick();

        self::assertSame(2, $this->rowsInTheQueue());
    }

    public function testTheLookIsQueuedEveryFiveMinutesByTheImagesSchedulerProcess(): void
    {
        $messages = new MainCheckSchedule(new SchedulesAcrossRestarts(new ArrayAdapter()))->getSchedule()->getRecurringMessages();

        self::assertEquals([RecurringMessage::every('5 minutes', new QueueMainChecks())->getTrigger()], array_map(static fn (RecurringMessage $message): object => $message->getTrigger(), $messages));
        self::assertMatchesRegularExpression('/messenger:consume [^\n]*\bscheduler_main_check\b[^\n]* scheduler_watcher\b/', (string) file_get_contents(dirname(__DIR__, 5).'/docker/entrypoint.sh'));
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
        new QueueMainChecksHandler($this->queuedMessages(), self::getContainer()->get(MessageBusInterface::class))();
    }

    /**
     * @return list<object>
     */
    private function waiting(): array
    {
        return array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), array_values([...$this->async()->all()]));
    }

    private function rowsInTheQueue(): int
    {
        $rows = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages');
        self::assertIsNumeric($rows);

        return (int) $rows;
    }
}
