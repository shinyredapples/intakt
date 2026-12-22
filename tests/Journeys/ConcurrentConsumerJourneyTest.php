<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Closure;
use Doctrine\DBAL\Connection;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ReviewerStopped;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\VerdictReceived;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerRateLimited;
use Intakt\Core\Review\UseCase\SeedSampleProject\SampleProject;
use Intakt\Core\Review\UseCase\SeedSampleProject\SampleRepository;
use Intakt\Plugin\SymfonyAiVendor\Contract\SymfonyAiVendorServices;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Tests\Journeys\Support\AccountPlaces;
use Intakt\Tests\Journeys\Support\CallRecords;
use Intakt\Tests\Journeys\Support\ConsumerProcess;
use Intakt\Tests\Journeys\Support\ConsumerState;
use Intakt\Tests\Journeys\Support\ContainerEnd;
use Intakt\Tests\Journeys\Support\InstanceDatabase;
use Intakt\Tests\Journeys\Support\JourneyTestCase;
use Intakt\Tests\Journeys\Support\MonotonicSeconds;
use Intakt\Tests\Journeys\Support\ProcParents;
use Intakt\Tests\Journeys\Support\QuietQueue;
use Intakt\Tests\Journeys\Support\RecordedProcess;
use Intakt\Tests\Journeys\Support\ReviewServer;
use Intakt\Tests\Journeys\Support\ScriptDirectory;
use Intakt\Tests\Journeys\Support\ScriptedCall;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\SemaphoreInterface;
use Symfony\Component\Uid\Uuid;

#[CoversNothing]
#[Group('journeys')]
final class ConcurrentConsumerJourneyTest extends JourneyTestCase
{
    private const string ROOT = __DIR__.'/../..';
    // Not a credential, because every model call of this journey is answered by the scripted HTTP client.
    private const string PLACEHOLDER_KEY = 'journey-placeholder';
    // Two workers, because the sample panel has two reviewers.
    private const int CONCURRENCY = 2;
    // Ten seconds per call, which no step's order depends on (the steps that need an order hold the calls), so every step stays well within 120 seconds.
    private const float WEIGHT_SECONDS = 10.0;
    private const float WAIT_SECONDS = 90.0;
    private const float POLL_SECONDS = 0.2;
    private const float STOP_SECONDS = 30.0;
    private const string APPROVAL = '{"findings":[],"verdict":"approve","resolved":[],"follow_ups":[]}';

    // Eight seconds, because docker/entrypoint.sh waits that long after its SIGTERM before it kills what still runs.
    private const float ENTRYPOINT_GRACE_SECONDS = 8.0;
    // Ten seconds, because Docker kills the whole container once its default stop timeout is over.
    private const float DOCKER_STOP_SECONDS = 10.0;
    // Two seconds for the calls of the consumers started late, because their workers read the script afresh and the journey must stay within its 240 seconds.
    private const float SHORT_WEIGHT_SECONDS = 2.0;
    private const int MESSAGE_LIMIT = 1;
    private const string STOP_ANSWER = 'Asked the reviewer to stop.';

    private string $directory = '';

    private ?ReviewServer $server = null;

    private ?ScriptDirectory $scripts = null;

    /** @var list<ConsumerProcess> */
    private array $consumers = [];

    public function testOneConcurrentConsumerOverlapsReviewersKeepsTheCapStopsAReviewerEndsWithinTheGraceAndIsStartedAgain(): void
    {
        $this->step('create the database', $this->createTheDatabase(...));
        $this->step('seed the sample project', $this->seedTheSampleProject(...));
        $scripts = $this->step('arm the scripted vendor', $this->armTheScriptedVendor(...));
        $dashboard = $this->step('boot a kernel on the instance', $this->bootAKernelOnTheInstance(...));
        $app = $this->containerOf($dashboard);
        $this->step('start the review server', $this->startTheReviewServer(...));
        $consumer = $this->step('start one concurrent consumer as the entrypoint does', fn (): ConsumerProcess => $this->startedConsumer(ConsumerProcess::command(self::CONCURRENCY)));
        $this->step('let the consumer learn that a reviewer message does not batch', function () use ($app, $scripts): void {
            $this->runTheFirstRound($app, $scripts);
        });
        $this->step('two reviewers of one round overlap', function () use ($app, $scripts): void {
            $this->reviewersOfOneRoundOverlap($app, $scripts);
        });
        $this->step('a reviewer call over the account cap waits until a place is free', function () use ($app, $scripts): void {
            $this->holdTheAccountCap($app, $scripts);
        });
        $this->step('a stop request cancels a running reviewer', function () use ($dashboard, $app, $scripts): void {
            $this->stopARunningReviewer($dashboard, $app, $scripts);
        });
        $this->step('a SIGTERM during a review ends the consumer within the grace time and keeps its messages', function () use ($consumer, $app, $scripts): void {
            $this->endTheConsumerAsDockerStopDoes($consumer, $app, $scripts);
        });
        $this->step('a consumer that reaches its message limit is started again with new workers', function () use ($app, $scripts): void {
            $this->replaceAConsumerAtItsMessageLimit($app, $scripts);
        });
    }

    // Held calls released first and the workers still in a call killed before the consumers get SIGTERM, because a consumer waits for the messages its workers run and a held call would hold its stop.
    protected function tearDown(): void
    {
        $this->scripts?->release();
        $this->killTheWorkersStillInACall();

        foreach ($this->consumers as $consumer) {
            $this->stopTheConsumer($consumer);
        }

        $this->server?->stop();

        if ('' !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
    }

    protected function journey(): string
    {
        return 'two reviewers in one concurrent consumer';
    }

    // A database of this run's own, in its own folder, because a single-file run otherwise shares var/ with every earlier run, whose consumers ended by SIGTERM or the message limit leave rows on the queue that keep it busy past the next run's quiet-queue wait.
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

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return ['ANTHROPIC_API_KEY' => self::PLACEHOLDER_KEY, 'INTAKT_CONFIG' => $this->configuration(), 'DATABASE_URL' => $this->databaseUrl()];
    }

    private function databaseUrl(): string
    {
        return 'sqlite:///'.$this->directory.'/data.db';
    }

    private function configuration(): string
    {
        return $this->directory.'/intakt.yaml';
    }

    // Armed once, before any worker starts, because each worker keeps the script it reads first.
    private function armTheScriptedVendor(): ScriptDirectory
    {
        $this->scripts = new ScriptDirectory($this->scriptPath(), new MonotonicClock());
        $this->scripts->arm(self::WEIGHT_SECONDS, [$this->approvingAnswer()]);

        return $this->scripts;
    }

    private function scriptPath(): string
    {
        return $this->directory.'/scripts';
    }

    // A streamed Messages API answer, because the Anthropic platform streams a review, carrying an approval without findings, so the judge needs no model call.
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

    // Never rebooted between requests, because the journey keeps using the container it took from the first kernel, and a reboot would shut that kernel down.
    private function bootAKernelOnTheInstance(): KernelBrowser
    {
        $dashboard = $this->dashboardWith($this->environment());
        $dashboard->disableReboot();

        return $dashboard;
    }

    // The browser's container is the test container, so the journey reaches the bus, the semaphores, the ledger and the database connection it needs.
    private function containerOf(KernelBrowser $dashboard): TestContainer
    {
        $container = $dashboard->getContainer();

        return $container instanceof TestContainer ? $container : self::fail('the kernel of the journey has no test container');
    }

    // On the run's own database, because its tools read the round under review from there.
    private function startTheReviewServer(): void
    {
        $this->server = ReviewServer::start($this->environment());
    }

    // On the instance's queue, with the review server's address, because each reviewer lists its tools there before its model call.
    /**
     * @param list<string>          $command
     * @param array<string, string> $variables
     */
    private function startedConsumer(array $command, array $variables = []): ConsumerProcess
    {
        $server = $this->server ?? self::fail('the review server did not start');

        $consumer = ConsumerProcess::startedIn(self::ROOT, $command, [
            ...$this->environment(),
            ...$variables,
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default',
            'INTAKT_JOURNEY_SCRIPTS' => $this->scriptPath(),
            'REVIEW_MCP_BASE_URL' => $server->address(),
        ]);
        $this->consumers[] = $consumer;

        return $consumer;
    }

    // Messenger runs the first message of a class alone until it knows the class does not batch, so the reviewers of the consumer's first round run one after the other.
    private function runTheFirstRound(TestContainer $app, ScriptDirectory $scripts): void
    {
        $this->roundStartedAtOnce($app);
        $calls = $this->endedCallsAfter($scripts, 0, 2);

        self::assertCount(2, $calls);
    }

    // Number null, so each round is the change's next one.
    private function roundStartedAtOnce(TestContainer $app): string
    {
        $round = new RequestedRound(SampleRepository::BRANCH, null, new ChangeSource($this->directory.'/sample', SampleRepository::BASE));
        $bus = $app->get(MessageBusInterface::class);
        $id = $bus->dispatch(new StartReview(SampleProject::NAME, SampleProject::TASK, $round))->last(HandledStamp::class)?->getResult();

        return is_string($id) ? $id : self::fail('the review start returned no round id');
    }

    // Only the calls after the first ones counted, because a call whose worker the journey killed never ends.
    /**
     * @return list<ScriptedCall>
     */
    private function endedCallsAfter(ScriptDirectory $scripts, int $before, int $count): array
    {
        $this->waitUntil(static fn (): bool => $count === count(array_filter(array_slice($scripts->calls(), $before), static fn (ScriptedCall $call): bool => null !== $call->endedAt)), sprintf('%d ended model calls after the first %d', $count, $before), $scripts);

        return array_slice($scripts->calls(), $before);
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

    // Both calls held until both started, so they overlap however late the second worker takes its message, instead of only when it does so within the script's weight. ConcurrentConsumerJourneyOverlapOrderTest forces the latest order on this method.
    private function reviewersOfOneRoundOverlap(TestContainer $app, ScriptDirectory $scripts): void
    {
        $before = count($scripts->calls());
        $scripts->hold();

        try {
            $this->openRound($app);
            $this->waitUntil(static fn (): bool => count($scripts->calls()) >= $before + 2, 'two held calls of the round', $scripts);
        } finally {
            $scripts->release();
        }

        $calls = $this->endedCallsAfter($scripts, $before, 2);
        $round = new CallRecords($calls);
        $recorded = json_encode($calls, JSON_THROW_ON_ERROR);

        self::assertSame(2, $round->count(), $recorded);
        self::assertSame(2, $round->mostAtOnce(), 'the two reviewers of one round did not run at the same time: '.$recorded);
        self::assertSame(2, $round->processes(), 'the two reviewers did not run in two workers: '.$recorded);
    }

    // Opened once no message is left on the queue, because the workers may still write for the earlier round after its calls ended, and SQLite refuses the opening's write at once while they hold the write lock (see QuietQueue). ConcurrentConsumerJourneyOrderTest forces that order on this method.
    private function openRound(TestContainer $app): string
    {
        return $this->quietQueue($app)->opened(fn (): string => $this->roundStartedAtOnce($app));
    }

    private function quietQueue(TestContainer $app): QuietQueue
    {
        return new QuietQueue($this->instanceDatabase($app), new MonotonicClock(), self::WAIT_SECONDS, $this->consumerState(...));
    }

    // Every place but one held by the journey once the earlier round's workers gave theirs back, so the two reviewers compete for the last one; whichever wins, its call is held until the other is seen refused and queued again, so the order never depends on the script's weight. The round opens directly, because nothing runs on the quiet queue the places were taken on.
    private function holdTheAccountCap(TestContainer $app, ScriptDirectory $scripts): void
    {
        $database = $this->instanceDatabase($app);
        $held = $this->allPlacesButOne($app);
        $before = count($scripts->calls());
        $scripts->hold();

        try {
            $round = $this->roundStartedAtOnce($app);
            $this->waitUntil(fn (): bool => count($scripts->calls()) > $before && $this->aReviewerOfTheRoundWasRefused($app, $database, $round), 'one call started and one reviewer of this round queued again', $scripts);
            $whileHeld = array_slice($scripts->calls(), $before);

            self::assertCount(1, $whileHeld, 'a second call started while every place but one was held');
            self::assertNull($whileHeld[0]->endedAt, 'the winning call ended before the refused reviewer was seen queued again, although the script directory still held it');

            $scripts->release();
            [$first, $second] = $this->endedCallsAfter($scripts, $before, 2);
        } finally {
            $scripts->release();
            array_walk($held, static fn (SemaphoreInterface $place): null => $place->release());
        }

        self::assertGreaterThanOrEqual($first->endedAt, $second->startedAt, 'the call over the cap started before the winning call ended');
    }

    // Taken only once the queue is quiet, because the workers of the earlier round give their places back only after their calls ended. ConcurrentConsumerJourneyOrderTest forces that order on this method.
    /**
     * @return list<SemaphoreInterface>
     */
    private function allPlacesButOne(TestContainer $app): array
    {
        return new AccountPlaces($app->get(SemaphoreFactory::class), VendorAccountLimit::semaphoreKey(Provider::Anthropic), $app->getParameter(SymfonyAiVendorServices::ACCOUNT_PARALLEL_CALLS), $this->quietQueue($app))->allButOneOnceQuiet();
    }

    private function instanceDatabase(TestContainer $app): InstanceDatabase
    {
        return new InstanceDatabase($app->get(Connection::class), $app->get(SerializerInterface::class));
    }

    // The last one started, because every step that waits for a quiet queue runs before a second consumer starts.
    private function consumerState(): string
    {
        return ConsumerState::inWords(array_last($this->consumers));
    }

    // A ReviewerRateLimited comes from a busy account or from the provider's rate limit, and the scripted vendor never limits; the caller also sees only the winning call started, so the refused reviewer made no call of its own.
    private function aReviewerOfTheRoundWasRefused(TestContainer $app, InstanceDatabase $database, string $round): bool
    {
        return array_any($this->reviewersOf($app, $round), static fn (string $reviewer): bool => $database->reviewerRetriedAfter($reviewer, ReviewerRateLimited::class));
    }

    /**
     * @return list<string>
     */
    private function reviewersOf(TestContainer $app, string $round): array
    {
        $ids = $app->get(Connection::class)->fetchFirstColumn('SELECT id FROM round_reviewer WHERE round_id = ?', [Uuid::fromString($round)], [UuidType::NAME]);

        return array_map(static fn (mixed $id): string => is_string($id) ? Uuid::fromString($id)->toRfc4122() : self::fail('a reviewer of the round has no id'), $ids);
    }

    // The reviewers' calls held until the Stop answer is in, so the stop is asked during the held call; the reviewer_stopped row is recorded once the call returns, because the agent hands control back only with the answer's progress.
    private function stopARunningReviewer(KernelBrowser $dashboard, TestContainer $app, ScriptDirectory $scripts): void
    {
        $before = count($scripts->calls());
        $scripts->hold();

        try {
            $round = $this->openRound($app);
            $this->waitUntil(static fn (): bool => count($scripts->calls()) >= $before + 2, 'two held calls of the round', $scripts);
            $reviewer = $this->pressStopOfOneReviewer($dashboard, $app, $round);
            $held = array_slice($scripts->calls(), $before);

            self::assertSame([null, null], array_map(static fn (ScriptedCall $call): ?float => $call->endedAt, $held), 'a call ended before the Stop answer was in: '.json_encode($held, JSON_THROW_ON_ERROR));
        } finally {
            $scripts->release();
        }

        $this->waitUntil(fn (): bool => $this->reviewerWasStopped($app, $round, $reviewer), sprintf('a reviewer_stopped row of reviewer %s in round %s', $reviewer, $round), $scripts);
        // Both calls waited out, because a call still in its weight would be held again by the next step's hold.
        $this->endedCallsAfter($scripts, $before, 2);
    }

    // Through the Stop form of the review's full record, the page that lists each reviewer with its own Stop, so the request passes the Host check, the form token and the ledger check as a user's press does.
    private function pressStopOfOneReviewer(KernelBrowser $dashboard, TestContainer $app, string $round): string
    {
        $page = $dashboard->request('GET', $app->get(UrlGeneratorInterface::class)->generate(DashboardRoutes::SHOW_REVIEW_RECORD, ['round' => $round]));
        $forms = $page->filter('form.stop-reviewer');

        if (0 === $forms->count() || 1 !== preg_match('#/reviewers/([^/]+)/stop$#', (string) $forms->first()->attr('action'), $match)) {
            $state = $page->filter('#round-'.$round.'-state');

            self::fail(sprintf('the review page offers no Stop for a reviewer of round %s, which it shows as: %s', $round, 0 === $state->count() ? 'missing' : $state->text()));
        }

        $dashboard->submit($forms->first()->form());

        self::assertStringContainsString(self::STOP_ANSWER, (string) $dashboard->getResponse()->getContent(), 'the Stop press did not answer that the reviewer was asked to stop');

        return $match[1];
    }

    private function reviewerWasStopped(TestContainer $app, string $round, string $reviewer): bool
    {
        $payloads = $app->get(LedgerPayloads::class);

        return array_any(iterator_to_array($app->get(Ledger::class)->readOfKind(LedgerEventKind::ReviewerStopped)), static function (RecordedEvent $row) use ($payloads, $round, $reviewer): bool {
            $stopped = $payloads->of($row, ReviewerStopped::class);

            return $stopped instanceof ReviewerStopped && $round === $stopped->round && $reviewer === $stopped->reviewer;
        });
    }

    // Both reviewers held in their calls, so the SIGTERM lands during a review; the consumer waits for the messages its workers run and they never get the signal, so the journey ends it as the entrypoint and Docker do after the grace, and the messages stay on the transport.
    private function endTheConsumerAsDockerStopDoes(ConsumerProcess $consumer, TestContainer $app, ScriptDirectory $scripts): void
    {
        $before = count($scripts->calls());
        $scripts->hold();

        try {
            $round = $this->openRound($app);
            $this->waitUntil(static fn (): bool => count($scripts->calls()) >= $before + 2, 'two held calls of the round', $scripts);
            $consumer->signal(SIGTERM);

            self::assertNull($consumer->endedWithin(self::ENTRYPOINT_GRACE_SECONDS), 'the consumer ended on SIGTERM alone although its reviewers were still in their calls');
            $end = new ContainerEnd($consumer, new MonotonicClock(), new ProcParents()->entryOf(...));

            self::assertTrue($end->killedWithItsWorkers($this->workersOf(array_slice($scripts->calls(), $before))), 'the consumer was not killed with its workers: '.$end->refusal());

            $ended = $consumer->endedWithin(self::DOCKER_STOP_SECONDS);
        } finally {
            $scripts->release();
        }

        self::assertNotNull($ended, sprintf('the consumer still ran %d seconds after its SIGTERM', self::DOCKER_STOP_SECONDS));
        $database = $this->instanceDatabase($app);
        self::assertTrue(array_all($this->reviewersOf($app, $round), $database->holdsReviewer(...)), 'a message of the interrupted reviewers is no longer on the transport');
    }

    // One process per worker, because the two calls may come from one worker, and that worker must be killed once.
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

    // Started again by the journey as the entrypoint's loop starts an ended consumer, because under --concurrency the message limit counts the consumer's messages and ends the whole consumer, not one of its workers.
    private function replaceAConsumerAtItsMessageLimit(TestContainer $app, ScriptDirectory $scripts): void
    {
        $scripts->arm(self::SHORT_WEIGHT_SECONDS, [$this->approvingAnswer()]);
        $before = count($scripts->calls());
        // At info level, because only there does its log name the limit it stopped on.
        $limited = $this->startedConsumer(ConsumerProcess::commandWithMessageLimit(self::CONCURRENCY, self::MESSAGE_LIMIT), ['INTAKT_LOG_LEVEL' => 'info']);
        $cut = $this->roundStartedAtOnce($app);

        $this->assertEndedOnItsMessageLimit($limited);
        self::assertTrue(array_all(array_slice($scripts->calls(), $before), static fn (ScriptedCall $call): bool => null !== $call->endedAt), 'the consumer ended on its limit with a call still open: '.json_encode(array_slice($scripts->calls(), $before), JSON_THROW_ON_ERROR));

        $this->runTheNextRoundInTheConsumerStartedAgain($app, $scripts);
        $database = $this->instanceDatabase($app);

        self::assertTrue(array_all($this->reviewersOf($app, $cut), fn (string $reviewer): bool => $database->holdsReviewer($reviewer) || $this->reviewerAnswered($app, $cut, $reviewer)), 'a reviewer of the round the limit cut has neither its verdict nor its message on the transport');
    }

    // A successful exit whose log names the limit, because a consumer that fails, or ends before it handled a message, must not pass as one that reached its limit.
    private function assertEndedOnItsMessageLimit(ConsumerProcess $limited): void
    {
        self::assertNotNull($limited->endedWithin(self::WAIT_SECONDS), 'the consumer did not end on its message limit');
        self::assertSame(0, $limited->exitCode(), 'the consumer at its message limit did not exit successfully: '.$limited->errorOutput());
        self::assertStringContainsString(sprintf('Worker stopped due to maximum count of %d messages processed', self::MESSAGE_LIMIT), $limited->errorOutput(), 'the consumer ended, but its log names no message limit');
    }

    // Only the calls made after the limited consumer ended count, because a call of the round the limit cut may also run in the consumer started again; a verdict of each reviewer of the next round, opened only then, can only come from one of those calls.
    private function runTheNextRoundInTheConsumerStartedAgain(TestContainer $app, ScriptDirectory $scripts): void
    {
        $afterLimit = count($scripts->calls());
        $replacement = $this->startedConsumer(ConsumerProcess::command(self::CONCURRENCY));
        $next = $this->roundStartedAtOnce($app);
        $reviewers = $this->reviewersOf($app, $next);
        $this->waitUntil(fn (): bool => array_all($reviewers, fn (string $reviewer): bool => $this->reviewerAnswered($app, $next, $reviewer)), sprintf('a verdict of each reviewer of round %s', $next), $scripts);
        $calls = array_slice($scripts->calls(), $afterLimit);

        self::assertGreaterThanOrEqual(count($reviewers), count($calls), 'fewer calls than reviewers after the consumer was started again');
        self::assertTrue(array_all($calls, static fn (ScriptedCall $call): bool => $replacement->isWorker($call->pid, $call->processStart)), 'a call after the message limit ran outside the workers of the consumer started again: '.json_encode($calls, JSON_THROW_ON_ERROR));
    }

    // Its verdict in the ledger, because a reviewer whose message was run no longer has it on the transport.
    private function reviewerAnswered(TestContainer $app, string $round, string $reviewer): bool
    {
        $payloads = $app->get(LedgerPayloads::class);

        return array_any(iterator_to_array($app->get(Ledger::class)->readOfKind(LedgerEventKind::VerdictReceived)), static function (RecordedEvent $row) use ($payloads, $round, $reviewer): bool {
            $verdict = $payloads->of($row, VerdictReceived::class);

            return $verdict instanceof VerdictReceived && $round === $verdict->round && $reviewer === $verdict->reviewer;
        });
    }

    // Each is checked to be a worker of one of this test's consumers first, because a recorded PID may since belong to another process; killWorker() then holds it through stopped parents up to the kill, and only the window between its last read and the signal stays open (see docs/architecture/journeys.md).
    private function killTheWorkersStillInACall(): void
    {
        foreach ($this->scripts?->calls() ?? [] as $call) {
            $owner = null === $call->endedAt ? array_find($this->consumers, static fn (ConsumerProcess $consumer): bool => $consumer->isWorker($call->pid, $call->processStart)) : null;
            // Not asserted, because a failed kill leaves the worker to its consumer's stop below, and tearDown must go on to stop every consumer.
            $owner?->killWorker($call->pid, $call->processStart);
        }
    }

    // Stopped as an install stops it, killed only when it outlives the wait, because a process left behind fails the journeys gate.
    private function stopTheConsumer(ConsumerProcess $consumer): void
    {
        if (!$consumer->isRunning()) {
            return;
        }

        $consumer->signal(SIGTERM);

        if (null === $consumer->endedWithin(self::STOP_SECONDS)) {
            $consumer->signal(SIGKILL);
        }
    }
}
