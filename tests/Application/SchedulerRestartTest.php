<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Closure;
use DateTimeImmutable;
use Intakt\Core\HandBack\UseCase\CheckMovedMains\MainCheckSchedule;
use Intakt\Core\HandBack\UseCase\CheckMovedMains\QueueMainChecks;
use Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims\ReleaseStrandedClaims;
use Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims\StrandedClaimsSchedule;
use Intakt\Core\Maintainer\UseCase\CheckBlockerStalls\BlockerStallSchedule;
use Intakt\Core\Maintainer\UseCase\CheckBlockerStalls\CheckBlockerStalls;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\CheckLandingSlots;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\LandingSchedule;
use Intakt\Core\Platform\Contract\PlatformServices;
use Intakt\Core\Platform\Contract\SchedulesAcrossRestarts;
use Intakt\Core\Review\UseCase\ExpireConversations\ExpireConversations;
use Intakt\Core\Review\UseCase\ExpireConversations\RetentionSchedule;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpSchedule;
use Intakt\Core\Review\UseCase\RunCatchUp\QueueCatchUp;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ProjectTurns;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherSchedule;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Tests\Core\Watcher\RecordedTitle;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMemoryLimitListener;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Yaml\Yaml;

// Symfony's own worker and scheduler transports on one MockClock, every process built anew over the checkpoints on disk alone, so the restarts of a real install are forced instead of waited for (#6115).
#[CoversClass(SchedulesAcrossRestarts::class)]
#[CoversClass(WatcherSchedule::class)]
#[CoversClass(ProjectTurns::class)]
#[CoversClass(RetentionSchedule::class)]
#[CoversClass(LandingSchedule::class)]
#[CoversClass(BlockerStallSchedule::class)]
#[CoversClass(StrandedClaimsSchedule::class)]
#[CoversClass(MainCheckSchedule::class)]
#[CoversClass(CatchUpSchedule::class)]
#[UsesClass(WatchedProjects::class)]
#[UsesClass(WatchPullRequests::class)]
final class SchedulerRestartTest extends KernelTestCase
{
    private const int PROCESS_SECONDS = 120;
    // One second, because that is how often the entrypoint's poll looks for an ended process.
    private const int RESTART_SECONDS = 1;
    private const int CEILING = 256 * 1024 * 1024;
    // With a fraction, because a real start never falls on a whole second and the checkpoint has to give the exact moment back.
    private const string START = '2026-12-01 10:00:00.123456';

    private string $checkpoints;

    private MockClock $clock;

    private DateTimeImmutable $start;

    /** @var array<string, list<string>> */
    private array $runs = [];

    private int $processes = 0;

    private int $lookSeconds = 0;

    public function testTheFiveMinuteTasksRunOnTimeThoughTheirProcessEndsEveryTwoMinutes(): void
    {
        $this->consumeForMinutes(21);

        self::assertGreaterThanOrEqual(10, $this->processes);
        self::assertSame(['5', '10', '15', '20'], $this->minutesOf(QueueMainChecks::class));
        self::assertSame(['5', '10', '15', '20'], $this->minutesOf(ReleaseStrandedClaims::class));
    }

    public function testTheTenMinuteTaskRunsOnTimeThoughItsProcessEndsEveryTwoMinutes(): void
    {
        $this->consumeForMinutes(21);

        self::assertSame(['10', '20'], $this->minutesOf(ExpireConversations::class));
    }

    public function testTheMinuteTasksRunOncePerMinuteForEachProjectWhenRestartsFallOnTheirMoments(): void
    {
        $this->consumeForMinutes(6);

        $everyMinute = ['1', '2', '3', '4', '5'];
        self::assertSame($everyMinute, $this->minutesOf(WatchPullRequests::class.' alpha'));
        self::assertSame($everyMinute, $this->minutesOf(WatchPullRequests::class.' beta'));
        self::assertSame($everyMinute, $this->minutesOf(CheckLandingSlots::class));
        self::assertSame($everyMinute, $this->minutesOf(CheckBlockerStalls::class));
        self::assertSame($everyMinute, $this->minutesOf(QueueCatchUp::class));
    }

    // The worst order: the process ends after each single message, so tasks due at one moment, two of them in one schedule, are spread over several processes.
    public function testNoTaskIsLostOrRunsTwiceWhenTheProcessPassesItsMemoryCeilingAfterEveryMessage(): void
    {
        $this->consumeForMinutes(11, static fn (): int => self::CEILING + 1);

        $everyMinute = array_map(strval(...), range(1, 10));
        self::assertSame($everyMinute, $this->minutesOf(WatchPullRequests::class.' alpha'));
        self::assertSame($everyMinute, $this->minutesOf(WatchPullRequests::class.' beta'));
        self::assertSame($everyMinute, $this->minutesOf(CheckLandingSlots::class));
        self::assertSame($everyMinute, $this->minutesOf(CheckBlockerStalls::class));
        self::assertSame($everyMinute, $this->minutesOf(QueueCatchUp::class));
        self::assertSame(['5', '10'], $this->minutesOf(QueueMainChecks::class));
        self::assertSame(['5', '10'], $this->minutesOf(ReleaseStrandedClaims::class));
        self::assertSame(['10'], $this->minutesOf(ExpireConversations::class));
        self::assertSame(array_sum(array_map(count(...), $this->runs)), $this->processes - 1);
    }

    // A look on a large ledger: it outlasts its own minute and passes the ceiling, so every new process finds the next look overdue already.
    public function testLooksLongerThanTheirIntervalHoldBackNoOtherTaskThoughEachEndsItsProcess(): void
    {
        $this->lookSeconds = 100;

        $this->consumeForMinutes(31, static fn (): int => self::CEILING + 1);

        self::assertSame([1, 2, 3, 4, 5, 6], $this->intervalsOf(QueueMainChecks::class, 5));
        self::assertSame([1, 2, 3, 4, 5, 6], $this->intervalsOf(ReleaseStrandedClaims::class, 5));
        self::assertSame([1, 2, 3], $this->intervalsOf(ExpireConversations::class, 10));
        self::assertGreaterThanOrEqual(15, count($this->minutesOf(CheckLandingSlots::class)));
        self::assertGreaterThanOrEqual(15, count($this->minutesOf(CheckBlockerStalls::class)));
        self::assertGreaterThanOrEqual(15, count($this->minutesOf(QueueCatchUp::class)));
    }

    public function testLooksLongerThanTheirIntervalTakeTurnsBetweenTheProjectsThoughEachEndsItsProcess(): void
    {
        $this->lookSeconds = 100;

        $this->consumeForMinutes(31, static fn (): int => self::CEILING + 1);

        $alpha = count($this->minutesOf(WatchPullRequests::class.' alpha'));
        $beta = count($this->minutesOf(WatchPullRequests::class.' beta'));
        self::assertGreaterThanOrEqual(15, $alpha + $beta);
        self::assertLessThanOrEqual(1, abs($alpha - $beta), sprintf('alpha had %d looks and beta %d.', $alpha, $beta));
    }

    public function testAfterALongStopEachTaskRunsOnceForAllItMissedAndThenKeepsItsOldMoments(): void
    {
        $this->consumeForMinutes(6);
        $this->runs = [];
        $this->clock->sleep(17 * 60);

        $this->consumeForMinutes(8);

        self::assertSame(['23', '25', '30'], $this->minutesOf(QueueMainChecks::class));
        self::assertSame(['23', '30'], $this->minutesOf(ExpireConversations::class));
        self::assertSame(['23', '24', '25', '26', '27', '28', '29', '30', '31'], $this->minutesOf(WatchPullRequests::class.' alpha'));
    }

    public function testAnInstallThatWatchesNoProjectKeepsAnEmptyWatcherSchedule(): void
    {
        $schedule = $this->watcher(new FilesystemAdapter(directory: $this->checkpoints))->getSchedule();

        self::assertSame([], $schedule->getRecurringMessages());
    }

    // The container's own schedules, because a schedule added to the shared consumer without a checkpoint would silently start afresh with every process.
    public function testEveryScheduleOfTheImagesSharedConsumerKeepsItsCheckpoint(): void
    {
        $schedules = $this->schedules(new FilesystemAdapter(directory: $this->checkpoints));
        self::assertEqualsCanonicalizing($this->receiversOfTheSharedConsumer(), array_keys($schedules));

        foreach ($schedules as $name => $built) {
            $wired = self::getContainer()->get($built::class);
            self::assertInstanceOf(ScheduleProviderInterface::class, $wired);
            self::assertSame(self::getContainer()->get(PlatformServices::SCHEDULE_CHECKPOINTS), $wired->getSchedule()->getState(), $name);
        }
    }

    // Read from the file, because the test environment replaces the pool with one in memory, which ends with its process.
    public function testAnInstallKeepsTheCheckpointsOutsideTheProcess(): void
    {
        /** @var array{framework: array{cache: array{pools: array<string, array{adapter: string}>}}} $config */
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/cache.yaml', Yaml::PARSE_CONSTANT);

        self::assertSame('cache.app', $config['framework']['cache']['pools'][PlatformServices::SCHEDULE_CHECKPOINTS]['adapter']);
    }

    protected function setUp(): void
    {
        $this->checkpoints = sys_get_temp_dir().'/intakt-scheduler-restart-'.bin2hex(random_bytes(6));
        $this->clock = new MockClock(self::START);
        $this->start = $this->clock->now();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->checkpoints);
        parent::tearDown();
    }

    /**
     * @param Closure(): int $memory
     */
    private function consumeForMinutes(int $minutes, ?Closure $memory = null): void
    {
        $end = $this->clock->now()->getTimestamp() + $minutes * 60;

        while ($this->clock->now()->getTimestamp() < $end) {
            $this->runOneProcess($end, $memory ?? static fn (): int => 0);
            $this->clock->sleep(self::RESTART_SECONDS);
        }
    }

    /**
     * @param Closure(): int $memory
     */
    private function runOneProcess(int $end, Closure $memory): void
    {
        ++$this->processes;
        $events = new EventDispatcher();
        // The ceiling is asked only after a message, because the forced reading would end an idle process at once.
        $events->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $running) use ($memory): void {
            if (!$running->isWorkerIdle()) {
                new StopWorkerOnMemoryLimitListener(self::CEILING, null, $memory)->onWorkerRunning($running);
            }
        });
        $schedules = $this->schedules(new FilesystemAdapter(directory: $this->checkpoints));
        $transports = [];

        // In the entrypoint's order, because the worker asks the first receiver first after every message.
        foreach ($this->receiversOfTheSharedConsumer() as $transport) {
            $transports[$transport] = new SchedulerTransport(new MessageGenerator($schedules[$transport], substr($transport, strlen('scheduler_')), $this->clock));
        }

        new Worker($transports, $this->recordingBus(), $events, clock: $this->clock)
            ->run(['time_limit' => min(self::PROCESS_SECONDS, $end - $this->clock->now()->getTimestamp())]);
    }

    /**
     * @return array<string, ScheduleProviderInterface>
     */
    private function schedules(FilesystemAdapter $checkpoints): array
    {
        $kept = new SchedulesAcrossRestarts($checkpoints);
        $named = [];

        foreach ([$this->watcher($checkpoints, 'alpha', 'beta'), new RetentionSchedule($kept), new LandingSchedule($kept), new BlockerStallSchedule($kept), new StrandedClaimsSchedule($kept), new MainCheckSchedule($kept), new CatchUpSchedule($kept)] as $schedule) {
            $named['scheduler_'.new ReflectionClass($schedule)->getAttributes(AsSchedule::class)[0]->newInstance()->name] = $schedule;
        }

        return $named;
    }

    /**
     * @return list<string>
     */
    private function receiversOfTheSharedConsumer(): array
    {
        $entrypoint = (string) file_get_contents(dirname(__DIR__, 2).'/docker/entrypoint.sh');
        self::assertSame(1, preg_match('/messenger:consume (scheduler_\w+(?: scheduler_\w+)+)/', $entrypoint, $consumed));

        return explode(' ', $consumed[1] ?? '');
    }

    private function watcher(FilesystemAdapter $checkpoints, string ...$names): WatcherSchedule
    {
        $projects = new WatchedProjects(array_fill_keys($names, ['repository' => 'repo', 'base' => 'main', 'task' => 'Review it.']), new RecordedTitle(), new TrustedAuthors());

        return new WatcherSchedule($projects, new ProjectTurns($projects, $checkpoints), new SchedulesAcrossRestarts($checkpoints));
    }

    private function recordingBus(): MessageBusInterface
    {
        $record = function (object $message): void {
            $task = $message instanceof WatchPullRequests ? WatchPullRequests::class.' '.$message->project : $message::class;
            $this->runs[$task][] = (string) intdiv($this->clock->now()->getTimestamp() - $this->start->getTimestamp(), 60);

            if ($message instanceof WatchPullRequests) {
                $this->clock->sleep($this->lookSeconds);
            }
        };
        $recorder = self::createStub(MiddlewareInterface::class);
        $recorder->method('handle')->willReturnCallback(static function (Envelope $envelope) use ($record): Envelope {
            $record($envelope->getMessage());

            return $envelope;
        });

        return new MessageBus([$recorder]);
    }

    /**
     * @return list<string>
     */
    private function minutesOf(string $task): array
    {
        return $this->runs[$task] ?? [];
    }

    // The number of the interval each run fell into, so a run may be late by part of an interval but none may be missing or doubled.
    /**
     * @return list<int>
     */
    private function intervalsOf(string $task, int $minutes): array
    {
        return array_map(static fn (string $minute): int => intdiv((int) $minute, $minutes), $this->minutesOf($task));
    }
}
