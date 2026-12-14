<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Closure;
use Doctrine\DBAL\Connection;
use Intakt\Core\Platform\Contract\PlatformServices;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\SeedSampleProject\SampleProject;
use Intakt\Core\Review\UseCase\SeedSampleProject\SampleRepository;
use Intakt\Tests\Journeys\Support\ConsumerProcess;
use Intakt\Tests\Journeys\Support\ContainerEnd;
use Intakt\Tests\Journeys\Support\JourneyTestCase;
use Intakt\Tests\Journeys\Support\MonotonicSeconds;
use Intakt\Tests\Journeys\Support\ProcParents;
use Intakt\Tests\Journeys\Support\RecordedProcess;
use Intakt\Tests\Journeys\Support\ReviewServer;
use Intakt\Tests\Journeys\Support\ScriptDirectory;
use Intakt\Tests\Journeys\Support\ScriptedCall;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

// A consumer ended as a hard stop ends its container, in the middle of a held reviewer call, so neither it nor its workers settle anything; the startup recovery then runs as docker/entrypoint.sh runs it, and a consumer started after it must finish the round long before the transport's redeliver timeout.
#[CoversNothing]
#[Group('journeys')]
final class ReviewerStartupRecoveryJourneyTest extends JourneyTestCase
{
    private const string ROOT = __DIR__.'/../..';
    // Not a credential, because every model call of this journey is answered by the scripted HTTP client.
    private const string PLACEHOLDER_KEY = 'journey-placeholder';
    // As the entrypoint starts its consumer, so the delivery is fetched by the consumer and reviewed in one of its workers.
    private const int CONCURRENCY = 2;
    private const float WEIGHT_SECONDS = 1.0;
    private const float WAIT_SECONDS = 60.0;
    private const float POLL_SECONDS = 0.2;
    private const float STOP_SECONDS = 30.0;
    // Far below the 5400-second redeliver timeout the transport keeps, so a round that only finished after that timeout cannot pass.
    private const float RECOVERED_WITHIN_SECONDS = 90.0;
    private const int REDELIVER_TIMEOUT = 5400;
    private const string APPROVAL = '{"findings":[],"verdict":"approve","resolved":[],"follow_ups":[]}';

    private string $directory = '';

    private ?ReviewServer $server = null;

    private ?ScriptDirectory $scripts = null;

    /** @var list<ConsumerProcess> */
    private array $consumers = [];

    public function testAConsumerKilledDuringAReviewIsReplacedAfterTheStartupRecoveryAndTheRoundFinishes(): void
    {
        $this->step('create the database', $this->createTheDatabase(...));
        $this->step('seed the sample project', $this->seedTheSampleProject(...));
        $scripts = $this->step('arm the scripted vendor', $this->armTheScriptedVendor(...));
        $app = $this->step('boot a kernel on the instance', $this->bootAKernelOnTheInstance(...));
        $this->step('the transport keeps its redeliver timeout', function () use ($app): void {
            self::assertSame(self::REDELIVER_TIMEOUT, $app->getParameter(PlatformServices::ASYNC_REDELIVER_TIMEOUT));
        });
        $this->step('start the review server', $this->startTheReviewServer(...));
        [$round, $killed] = $this->step('a consumer is killed with its workers while a reviewer call runs', fn (): array => $this->killAConsumerDuringAReview($app, $scripts));
        $this->step('the startup recovery gives back its deliveries and ends the hold', function () use ($app, $killed): void {
            $this->recoverAsTheEntrypointDoes($app, $killed);
        });
        $this->step('a replacement consumer finishes the round while two more recoveries leave its delivery and hold alone', function () use ($app, $scripts, $round): void {
            $this->finishTheRoundInAReplacement($app, $scripts, $round);
        });
    }

    protected function tearDown(): void
    {
        $this->scripts?->release();

        foreach ($this->consumers as $consumer) {
            if ($consumer->isRunning()) {
                $consumer->signal(SIGTERM);

                if (null === $consumer->endedWithin(self::STOP_SECONDS)) {
                    $consumer->signal(SIGKILL);
                }
            }
        }

        $this->server?->stop();

        if ('' !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
    }

    protected function journey(): string
    {
        return 'reviewers resumed after a killed consumer';
    }

    private function createTheDatabase(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-journey-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);

        self::assertStringContainsString('[OK]', $this->console(['doctrine:migrations:migrate'], $this->environment()));
    }

    // Rebuilt again after the seed, because the sample project counts only in a container built after it was written.
    private function seedTheSampleProject(): void
    {
        $this->rebuildContainer($this->environment());
        $output = $this->console(['intakt:sample:seed', $this->directory.'/sample', $this->configuration()], $this->environment());
        $this->rebuildContainer($this->environment());

        self::assertStringContainsString('Built the sample repository', $output);
    }

    // Armed once, before any worker starts, because each worker keeps the script it reads first.
    private function armTheScriptedVendor(): ScriptDirectory
    {
        $this->scripts = new ScriptDirectory($this->directory.'/scripts', new MonotonicClock());
        $this->scripts->arm(self::WEIGHT_SECONDS, [$this->approvingAnswer()]);

        return $this->scripts;
    }

    private function bootAKernelOnTheInstance(): TestContainer
    {
        $dashboard = $this->dashboardWith($this->environment());
        $dashboard->disableReboot();
        $container = $dashboard->getContainer();

        return $container instanceof TestContainer ? $container : self::fail('the kernel of the journey has no test container');
    }

    private function startTheReviewServer(): void
    {
        $this->server = ReviewServer::start($this->environment());
    }

    // The first reviewer message of a consumer runs alone until Messenger knows it does not batch, so one call is held while the consumer may have fetched more; returns the round and the delivery of the reviewer whose call was cut.
    /**
     * @return array{string, string}
     */
    private function killAConsumerDuringAReview(TestContainer $app, ScriptDirectory $scripts): array
    {
        $consumer = $this->startedConsumer();
        $scripts->hold();

        try {
            $round = $this->roundStarted($app);
            $this->waitUntil(static fn (): bool => [] !== $scripts->calls(), 'a held reviewer call', $scripts);
            $deliveryId = $this->liveHoldOf($app, $round);

            self::assertNotNull($this->deliveredAt($app, $deliveryId), 'the running reviewer\'s delivery is not marked delivered on the queue');

            $end = new ContainerEnd($consumer, new MonotonicClock(), new ProcParents()->entryOf(...));
            self::assertTrue($end->killedWithItsWorkers($this->workersOf($scripts->calls())), 'the consumer was not killed with its workers: '.$end->refusal());
            self::assertNotNull($consumer->endedWithin(self::STOP_SECONDS), 'the killed consumer still runs');
        } finally {
            $scripts->release();
        }

        self::assertNotNull($this->deliveredAt($app, $deliveryId), 'the killed consumer settled its delivery');
        self::assertSame([ReviewerState::Running->value, null], $this->holdOf($app, $deliveryId));

        return [$round, $deliveryId];
    }

    // Every delivered row was taken by the killed consumer, the only one that ran, so the recovery must give back each of them.
    private function recoverAsTheEntrypointDoes(TestContainer $app, string $killed): void
    {
        $left = $this->deliveredRows($app);

        $output = $this->console(['intakt:messenger:recover-async-deliveries'], $this->queueEnvironment());

        self::assertGreaterThanOrEqual(1, $left);
        self::assertStringContainsString(sprintf('Deliveries given back to the async queue: %d.', $left), $output);
        self::assertSame(0, $this->deliveredRows($app));
        [$state, $endedAt] = $this->holdOf($app, $killed);
        self::assertSame(ReviewerState::Running->value, $state);
        self::assertNotNull($endedAt, 'the hold of the killed consumer\'s reviewer did not end');
    }

    // The replacement's first call is held through two more recoveries, as a second start beside a live consumer would run them; the deadline starts after the recovery, so the whole replacement counts.
    private function finishTheRoundInAReplacement(TestContainer $app, ScriptDirectory $scripts, string $round): void
    {
        $startedAt = MonotonicSeconds::now();
        $before = count($scripts->calls());
        $scripts->hold();

        try {
            $this->startedConsumer();
            $this->waitUntil(static fn (): bool => count($scripts->calls()) > $before, 'a held call of the replacement', $scripts);
            $deliveryId = $this->liveHoldOf($app, $round);
            $deliveredAt = $this->deliveredAt($app, $deliveryId);

            foreach (['first', 'second'] as $run) {
                $output = $this->console(['intakt:messenger:recover-async-deliveries'], $this->queueEnvironment());

                self::assertStringContainsString('Deliveries given back to the async queue: 0.', $output, sprintf('the %s recovery beside the replacement gave a delivery back', $run));
                self::assertSame([ReviewerState::Running->value, null], $this->holdOf($app, $deliveryId), sprintf('the %s recovery changed the replacement\'s hold', $run));
                self::assertSame($deliveredAt, $this->deliveredAt($app, $deliveryId), sprintf('the %s recovery changed the replacement\'s delivery', $run));
            }

            self::assertNotNull($deliveredAt);
        } finally {
            $scripts->release();
        }

        $this->waitUntil(fn (): bool => RoundState::Judged->value === $this->roundState($app, $round), 'the judged round', $scripts);
        $took = MonotonicSeconds::now() - $startedAt;

        self::assertLessThan(self::RECOVERED_WITHIN_SECONDS, $took);
        self::assertSame([ReviewerState::Verdict->value, ReviewerState::Verdict->value], $this->statesOf($app, $round));
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return ['ANTHROPIC_API_KEY' => self::PLACEHOLDER_KEY, 'INTAKT_CONFIG' => $this->configuration(), 'DATABASE_URL' => 'sqlite:///'.$this->directory.'/data.db'];
    }

    private function configuration(): string
    {
        return $this->directory.'/intakt.yaml';
    }

    // A streamed Messages API answer carrying an approval without findings, so the judge needs no model call.
    /**
     * @return array{content_type: string, body: string}
     */
    private function approvingAnswer(): array
    {
        $usage = ['input_tokens' => 10, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0];
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg_journey', 'type' => 'message', 'role' => 'assistant', 'model' => 'journey-model', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => [...$usage, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => self::APPROVAL]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => [...$usage, 'output_tokens' => 20]],
            ['type' => 'message_stop'],
        ];
        $body = implode('', array_map(static fn (array $event): string => sprintf("event: %s\ndata: %s\n\n", $event['type'], json_encode($event, JSON_THROW_ON_ERROR)), $events));

        return ['content_type' => 'text/event-stream', 'body' => $body];
    }

    private function startedConsumer(): ConsumerProcess
    {
        $server = $this->server ?? self::fail('the review server did not start');
        $consumer = ConsumerProcess::startedIn(self::ROOT, ConsumerProcess::command(self::CONCURRENCY), [
            ...$this->queueEnvironment(),
            'INTAKT_JOURNEY_SCRIPTS' => $this->directory.'/scripts',
            'REVIEW_MCP_BASE_URL' => $server->address(),
        ]);
        $this->consumers[] = $consumer;

        return $consumer;
    }

    private function roundStarted(TestContainer $app): string
    {
        $round = new RequestedRound(SampleRepository::BRANCH, null, new ChangeSource($this->directory.'/sample', SampleRepository::BASE));
        $id = $app->get(MessageBusInterface::class)->dispatch(new StartReview(SampleProject::NAME, SampleProject::TASK, $round))->last(HandledStamp::class)?->getResult();

        return is_string($id) ? $id : self::fail('the review start returned no round id');
    }

    /**
     * @param Closure(): bool $seen
     */
    private function waitUntil(Closure $seen, string $what, ScriptDirectory $scripts): void
    {
        $until = MonotonicSeconds::now() + self::WAIT_SECONDS;
        $clock = new MonotonicClock();

        while (!$seen()) {
            if (MonotonicSeconds::now() > $until) {
                self::fail(sprintf('waited %d seconds for %s; the script directory holds %s', self::WAIT_SECONDS, $what, json_encode($scripts->calls(), JSON_THROW_ON_ERROR)));
            }

            $clock->sleep(self::POLL_SECONDS);
        }
    }

    // The delivery of the one reviewer a live consumer holds, read straight from the rows, so the journey sees the delivery and hold the recovery judges; a running reviewer whose hold already ended waits for its next delivery and holds nothing.
    private function liveHoldOf(TestContainer $app, string $round): string
    {
        $held = $app->get(Connection::class)->fetchFirstColumn('SELECT delivery_id FROM round_reviewer WHERE round_id = ? AND state = ? AND hold_ended_at IS NULL', [Uuid::fromString($round), ReviewerState::Running->value], [UuidType::NAME]);
        self::assertCount(1, $held, 'not exactly one reviewer of the round is held');

        return is_scalar($held[0]) ? (string) $held[0] : self::fail('the held reviewer names no delivery');
    }

    private function deliveredAt(TestContainer $app, string $deliveryId): ?string
    {
        $deliveredAt = $app->get(Connection::class)->fetchOne('SELECT delivered_at FROM messenger_messages WHERE id = ? AND queue_name = ?', [$deliveryId, 'default']);

        return is_string($deliveredAt) ? $deliveredAt : null;
    }

    // One process per worker, because the held call names the worker that runs it.
    /**
     * @param list<ScriptedCall> $calls
     *
     * @return list<RecordedProcess>
     */
    private function workersOf(array $calls): array
    {
        $workers = [];

        foreach ($calls as $call) {
            $workers[$call->pid] = new RecordedProcess($call->pid, $call->processStart);
        }

        return array_values($workers);
    }

    /**
     * @return array{?string, ?string}
     */
    private function holdOf(TestContainer $app, string $deliveryId): array
    {
        $row = $app->get(Connection::class)->fetchAssociative('SELECT state, hold_ended_at FROM round_reviewer WHERE delivery_id = ?', [$deliveryId]);
        self::assertIsArray($row, 'no reviewer names the delivery');

        return [is_string($row['state']) ? $row['state'] : null, is_string($row['hold_ended_at']) ? $row['hold_ended_at'] : null];
    }

    private function deliveredRows(TestContainer $app): int
    {
        $count = $app->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ? AND delivered_at IS NOT NULL', ['default']);

        return is_numeric($count) ? (int) $count : self::fail('the queue cannot be counted');
    }

    // The consumers and the recovery read the instance's own Doctrine queue, as in the container, where the test settings would point them at memory.
    /**
     * @return array<string, string>
     */
    private function queueEnvironment(): array
    {
        return [...$this->environment(), 'MESSENGER_TRANSPORT_DSN' => 'doctrine://default'];
    }

    private function roundState(TestContainer $app, string $round): ?string
    {
        $state = $app->get(Connection::class)->fetchOne('SELECT state FROM review_round WHERE id = ?', [Uuid::fromString($round)], [UuidType::NAME]);

        return is_string($state) ? $state : null;
    }

    /**
     * @return list<string>
     */
    private function statesOf(TestContainer $app, string $round): array
    {
        $states = $app->get(Connection::class)->fetchFirstColumn('SELECT state FROM round_reviewer WHERE round_id = ? ORDER BY panel_position', [Uuid::fromString($round)], [UuidType::NAME]);

        return array_map(static fn (mixed $state): string => is_string($state) ? $state : self::fail('a reviewer has no state'), $states);
    }
}
