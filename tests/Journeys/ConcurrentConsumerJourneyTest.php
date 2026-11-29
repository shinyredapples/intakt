<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\SeedSampleProject\SampleProject;
use Intakt\Core\Review\UseCase\SeedSampleProject\SampleRepository;
use Intakt\Plugin\SymfonyAiVendor\Contract\SymfonyAiVendorServices;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Tests\Journeys\Support\ConsumerProcess;
use Intakt\Tests\Journeys\Support\InstanceDatabase;
use Intakt\Tests\Journeys\Support\JourneyTestCase;
use Intakt\Tests\Journeys\Support\ReviewServer;
use Intakt\Tests\Journeys\Support\ScriptDirectory;
use Intakt\Tests\Journeys\Support\ScriptedCall;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\SemaphoreInterface;

// Over the shipped reviewer, its account cap and its stop check, answered by a scripted Anthropic API, because a later part starts the container's consumer as one `messenger:consume async --concurrency` process only if these cases hold.
#[CoversNothing]
#[Group('journeys')]
final class ConcurrentConsumerJourneyTest extends JourneyTestCase
{
    private const string ROOT = __DIR__.'/../..';
    // Not a credential, because the scripted API ignores it; the seed only checks that a key is present.
    private const string PLACEHOLDER_KEY = 'journey-placeholder';
    private const int CONCURRENCY = 2;
    // Each call lasts at least this long, so the intervals of the steps that hold no calls are measurable, and no longer so the whole journey stays well inside its limit; the overlap, cap and stop steps hold their calls on top of it until they release them.
    private const float CALL_SECONDS = 4.0;
    // Longer than the entrypoint's grace, so SIGTERM reaches the consumer while a review is in flight and stays so.
    private const float LONG_CALL_SECONDS = 30.0;
    // Docker's default stop timeout, because Docker kills the container once it is over.
    private const float GRACE_SECONDS = 10.0;
    // What docker/entrypoint.sh waits after its SIGTERM, because it kills what still runs once the wait is over.
    private const float ENTRYPOINT_WAIT_SECONDS = 8.0;
    private const float WAIT_SECONDS = 40.0;
    private const string QUEUE_VARIABLE = 'MESSENGER_TRANSPORT_DSN';
    private const string SHARED_QUEUE = 'doctrine://default';
    private const string APPROVE = '{"verdict":"approve","findings":[],"resolved":[],"follow_ups":[]}';

    private string $directory = '';

    private int $round = 0;

    private string $roundId = '';

    /** @var list<SemaphoreInterface> */
    private array $held = [];

    private ?ReviewServer $server = null;

    /** @var list<ConsumerProcess> */
    private array $consumers = [];

    public function testOneConcurrentConsumerRunsReviewersTogetherHoldsTheAccountCapStopsAReviewerEndsOnSigtermAndIsReplacedAtItsLimit(): void
    {
        $this->step('create the database', fn () => self::assertStringContainsString('[OK]', $this->console(['doctrine:migrations:migrate'])));
        $this->step('seed the sample project', $this->seedTheSampleProject(...));
        $this->step('start the dashboard the reviewers read the change through', fn () => $this->server = ReviewServer::start());
        $this->step('start one consumer with --concurrency', $this->startTheConsumer(...));
        $this->step('run the first round, whose reviewers run one after the other', $this->runTheFirstRoundCold(...));
        $this->step('run two reviewers of one round at the same time', $this->runTwoReviewersTogether(...));
        $this->step('refuse a call over the account cap and start it once a place is free', $this->holdTheAccountCap(...));
        $this->step('cancel a running reviewer on a stop request', $this->stopARunningReviewer(...));
        $this->step('end the idle consumer on SIGTERM', $this->endTheIdleConsumer(...));
        $this->step('replace a consumer at its message limit (the default fetch size leaves a fetched message behind)', $this->replaceAConsumerAtItsMessageLimit(...));
        $this->step('end a consumer on SIGTERM during a review within the grace time, the message kept', $this->endOnSigtermDuringAReview(...));
    }

    // Each recorded worker is killed only through killWorker(), which checks it is still a worker of that consumer while the consumer and the processes above the worker are stopped, so a PID the system gave to another process is never signalled.
    protected function tearDown(): void
    {
        $calls = '' === $this->directory ? [] : $this->scripts()->calls();

        foreach ($this->consumers as $consumer) {
            foreach ($calls as $call) {
                $consumer->killWorker($call->pid, $call->processStart);
            }

            $consumer->kill();
        }

        $this->releaseAccountPlaces();
        $this->server?->stop();

        if ('' !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
    }

    protected function journey(): string
    {
        return 'concurrent consumer';
    }

    private function seedTheSampleProject(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-journey-'.bin2hex(random_bytes(6));
        $this->rebuildContainer($this->environment());
        $output = $this->console(['intakt:sample:seed', $this->directory.'/sample', $this->configuration()], $this->environment());

        self::assertStringContainsString('Built the sample repository', $output);
        // Again after the seed, because the sample project lives in the compiled container.
        $this->rebuildContainer($this->environment());
        new Filesystem()->mkdir($this->scriptPath());
    }

    private function startTheConsumer(): void
    {
        $this->scripts()->arm(self::CALL_SECONDS, [$this->approvingStream()]);
        $this->consume([]);
    }

    // A consumer learns from the first message of a class whether its handler batches, and runs that message alone until then (ParallelExecutionStrategy::shouldPauseConsumption()), so a fresh consumer never overlaps the first two reviewers of a round.
    private function runTheFirstRoundCold(): void
    {
        $calls = $this->callsOfARound($this->openRound(...));
        $this->report('the first round of a fresh consumer', $calls);

        self::assertCount(2, $calls);
        self::assertSame(1, $this->mostAtOnce($calls));
    }

    // The calls are held until both have started, so two reviewers that run in two workers overlap by construction however late a worker takes its message, and one that runs after the other never starts while the first is held; the one consumer's two workers are where they ran.
    private function runTwoReviewersTogether(): void
    {
        $before = count($this->scripts()->calls());
        $this->scripts()->hold();
        $this->openRound();

        $this->waitUntil(fn (): bool => 2 <= count(array_slice($this->scripts()->calls(), $before)), 'the two reviewers of the round did not both start while their calls were held');
        $this->scripts()->release();
        $this->waitForTheJudge();
        $calls = array_slice($this->scripts()->calls(), $before);
        $this->report('two reviewers of one round', $calls);

        self::assertCount(2, $calls);
        self::assertSame(2, $this->mostAtOnce($calls));
        self::assertNotSame($calls[0]->pid, $calls[1]->pid);

        foreach ($calls as $call) {
            self::assertTrue($this->consumer()->isWorker($call->pid, $call->processStart), 'call '.$call->number.' ran outside the consumer\'s workers');
        }
    }

    // The account's cap is 3; the journey holds two places of the same semaphore, so the two reviewers in two workers compete for the last one, and the one refused waits on the transport for its retry. The winner's call is held until both are seen, so the step does not depend on which of the two happens first.
    private function holdTheAccountCap(): void
    {
        $this->takeAccountPlaces($this->accountCap() - 1);
        $before = count($this->scripts()->calls());
        $this->scripts()->hold();
        $this->openRound();

        $this->waitUntil(fn (): bool => 1 <= count(array_slice($this->scripts()->calls(), $before)) && 1 <= $this->database()->retried(ReviewWithReviewer::class), 'no call started under the cap with the one over it sent back for a retry');
        self::assertCount(1, array_slice($this->scripts()->calls(), $before), 'a call started over the account cap');
        $this->scripts()->release();
        $this->waitForTheJudge();
        $calls = array_slice($this->scripts()->calls(), $before);
        $this->releaseAccountPlaces();
        $this->report('two reviewers behind the account cap', $calls);

        self::assertCount(2, $calls);
        self::assertSame(1, $this->mostAtOnce($calls));
        self::assertGreaterThanOrEqual($calls[0]->endedAt, $calls[1]->startedAt);
    }

    // The calls are held until the Stop answer is in, so the stop is asked during the targeted reviewer's call whatever the request takes, and recorded once the call returns, because the reviewer's stop check runs at each streamed delta.
    private function stopARunningReviewer(): void
    {
        $stopped = $this->database()->ledgerRows('reviewer_stopped');
        $before = count($this->scripts()->calls());
        $this->scripts()->hold();
        $this->openRound();
        // Booted and served once before the calls start, because booting the kernel and its first page take about as long as a held call.
        $dashboard = $this->dashboardWith($this->environment());
        $dashboard->request('GET', '/reviews/'.$this->roundId.'/record');

        $this->waitUntil(fn (): bool => 2 <= count(array_slice($this->scripts()->calls(), $before)), 'the two reviewers did not both start');
        $reviewer = $this->database()->payloads('reviewer_started', 1)[0]['reviewer'] ?? null;
        // The full record, because the review page's own view offers only the round's Stop, and the reviewer's Stop form sits in the round's table there.
        $page = $dashboard->request('GET', '/reviews/'.$this->roundId.'/record');
        $reviewer = is_string($reviewer) ? $reviewer : self::fail('no reviewer started');
        $stop = $page->filter('#round-'.$this->roundId.'-reviewer-'.$reviewer.'-stop form.stop-reviewer');
        $answer = $dashboard->submit($stop->form());

        self::assertStringContainsString('Asked the reviewer to stop.', $answer->text());
        self::assertSame([null, null], array_map(static fn (ScriptedCall $call): ?float => $call->endedAt, array_slice($this->scripts()->calls(), $before)), 'a call of the round ended before the stop was asked');
        $this->scripts()->release();
        $this->waitForTheJudge();
        self::assertSame($stopped + 1, $this->database()->ledgerRows('reviewer_stopped'));
        self::assertSame($reviewer, $this->database()->payloads('reviewer_stopped', 1)[0]['reviewer'] ?? null);
    }

    private function endTheIdleConsumer(): void
    {
        $this->consumer()->signal(SIGTERM);
        $ended = $this->consumer()->endedWithin(self::GRACE_SECONDS);
        $this->measured(sprintf('the idle consumer ended %.2f s after SIGTERM', $ended ?? INF));

        self::assertNotNull($ended, 'the idle consumer did not end on SIGTERM');
    }

    // Pinned as observed, not as wished for, because a consumer at --limit fetches --fetch-size messages at once, by default its --concurrency, handles one and leaves the other delivered and unacknowledged, which the Doctrine transport hands out again only after redeliver_timeout (90 minutes); with --fetch-size=1 it leaves none.
    private function replaceAConsumerAtItsMessageLimit(): void
    {
        $this->openRoundWithQueuedReviewers();
        $waiting = $this->database()->waiting();

        $this->consumeToTheLimit([]);
        $this->measured(sprintf('--limit=1 with the default fetch size: %d of %d messages handled, %d fetched and left unacknowledged', $waiting - $this->database()->waiting(), $waiting, $this->database()->fetchedNotAcknowledged()));

        self::assertSame($waiting - 1, $this->database()->waiting(), 'the consumer did not handle exactly one message');
        self::assertSame(1, $this->database()->fetchedNotAcknowledged(), 'the default fetch size left no fetched message behind');
        // As the transport's redelivery time would, so the replacement can fetch it.
        $this->database()->makeFetchedMessagesAvailable();

        $this->consumeToTheLimit(['--fetch-size=1']);
        $this->measured(sprintf('replacement with --limit=1 --fetch-size=1: %d more message handled, %d fetched and left unacknowledged', $waiting - 1 - $this->database()->waiting(), $this->database()->fetchedNotAcknowledged()));

        self::assertSame($waiting - 2, $this->database()->waiting(), 'the replacement did not handle exactly one message');
        self::assertSame(0, $this->database()->fetchedNotAcknowledged(), 'a fetch size of one left a fetched message behind');
    }

    // Observed: the consumer does not end on SIGTERM while its workers hold a message, as a consumer without --concurrency does not, so the entrypoint's kill after its wait ends it, and with it the container, inside Docker's stop timeout; the messages in flight stay on the transport.
    private function endOnSigtermDuringAReview(): void
    {
        $this->openRoundWithQueuedReviewers();
        $queued = $this->database()->queued(ReviewWithReviewer::class);
        $before = count($this->scripts()->calls());
        // Read only by the fresh workers of the next consumer, because a worker keeps the script it read first.
        $this->scripts()->arm(self::LONG_CALL_SECONDS, [$this->approvingStream()]);
        $consumer = $this->consume([]);

        $this->waitUntil(fn (): bool => 1 <= count(array_slice($this->scripts()->calls(), $before)), 'no reviewer started');
        $consumer->signal(SIGTERM);

        self::assertNull($consumer->endedWithin(self::ENTRYPOINT_WAIT_SECONDS), 'the consumer ended on SIGTERM during a review');
        $this->killAsTheContainerStops($consumer, array_slice($this->scripts()->calls(), $before));
        $ended = $consumer->endedWithin(self::GRACE_SECONDS);
        $this->measured(sprintf('the consumer still ran %.0f s after SIGTERM during a review and ended %.2f s after SIGTERM once killed; %d of %d queued reviewer messages still on the transport', self::ENTRYPOINT_WAIT_SECONDS, $ended ?? INF, $this->database()->queued(ReviewWithReviewer::class), $queued));

        self::assertNotNull($ended, 'the killed consumer did not end within the grace time');
        self::assertSame($queued, $this->database()->queued(ReviewWithReviewer::class), 'an interrupted message left the transport');
    }

    /**
     * @param list<ScriptedCall> $calls
     */
    private function report(string $what, array $calls): void
    {
        $first = $calls[0]->startedAt ?? 0.0;
        $intervals = array_map(static fn (ScriptedCall $call): string => sprintf('call %d in worker %d from %.2f s to %.2f s', $call->number, $call->pid, $call->startedAt - $first, ($call->endedAt ?? INF) - $first), $calls);

        $this->measured($what.': '.implode('; ', $intervals));
    }

    // On standard error, so the measured times reach the run's log without counting as output of the test.
    private function measured(string $line): void
    {
        fwrite(STDERR, 'journey measured: '.$line."\n");
    }

    private function scripts(): ScriptDirectory
    {
        return new ScriptDirectory($this->scriptPath(), new MonotonicClock());
    }

    private function releaseAccountPlaces(): void
    {
        foreach ($this->held as $semaphore) {
            $semaphore->release();
        }

        $this->held = [];
    }

    /**
     * @return array<string,string>
     */
    private function environment(): array
    {
        return ['ANTHROPIC_API_KEY' => self::PLACEHOLDER_KEY, 'INTAKT_CONFIG' => $this->configuration()];
    }

    private function configuration(): string
    {
        return $this->directory.'/intakt.yaml';
    }

    private function scriptPath(): string
    {
        return $this->directory.'/script';
    }

    // An approving verdict streamed in two deltas, because the reviewer's stop check runs at each one.
    /**
     * @return array{content_type: string, body: string}
     */
    private function approvingStream(): array
    {
        $usage = ['input_tokens' => 10, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0];
        $half = intdiv(strlen(self::APPROVE), 2);
        $events = [
            'message_start' => ['type' => 'message_start', 'message' => ['id' => 'msg_journey', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => [...$usage, 'output_tokens' => 1]]],
            'content_block_start' => ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ];
        $body = '';

        foreach ($events as $name => $data) {
            $body .= $this->event($name, $data);
        }

        foreach ([substr(self::APPROVE, 0, $half), substr(self::APPROVE, $half)] as $text) {
            $body .= $this->event('content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]]);
        }

        $body .= $this->event('content_block_stop', ['type' => 'content_block_stop', 'index' => 0]);
        $body .= $this->event('message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => [...$usage, 'output_tokens' => 20]]);
        $body .= $this->event('message_stop', ['type' => 'message_stop']);

        return ['content_type' => 'text/event-stream', 'body' => $body];
    }

    /**
     * @param list<string> $options
     */
    private function consume(array $options): ConsumerProcess
    {
        $consumer = ConsumerProcess::startedWith(self::ROOT, ConsumerProcess::command(self::CONCURRENCY, $options), [
            ...$this->environment(),
            self::QUEUE_VARIABLE => self::SHARED_QUEUE,
            'INTAKT_JOURNEY_SCRIPTS' => $this->scriptPath(),
            'DASHBOARD_PORT' => (string) $this->server?->port,
            'REVIEW_MCP_BASE_URL' => (string) $this->server?->address(),
        ]);
        $this->consumers[] = $consumer;

        return $consumer;
    }

    private function openRound(): void
    {
        ++$this->round;
        $bus = $this->serviceWith(MessageBusInterface::class, $this->environment());
        $requested = new RequestedRound(SampleRepository::BRANCH, $this->round, new ChangeSource($this->directory.'/sample', SampleRepository::BASE));
        $id = $bus->dispatch(new StartReview(SampleProject::NAME, SampleProject::TASK, $requested))->last(HandledStamp::class)?->getResult();
        $this->roundId = is_string($id) ? $id : throw new RuntimeException('The review start returned no round id.');
    }

    /**
     * @param callable(): void $open
     *
     * @return list<ScriptedCall>
     */
    private function callsOfARound(callable $open): array
    {
        $before = count($this->scripts()->calls());
        $open();
        $this->waitForTheJudge();

        return array_slice($this->scripts()->calls(), $before);
    }

    /**
     * @param list<ScriptedCall> $calls
     */
    private function mostAtOnce(array $calls): int
    {
        $most = 0;

        foreach ($calls as $call) {
            $running = array_filter($calls, static fn (ScriptedCall $other): bool => $other->startedAt <= $call->startedAt && $call->startedAt < ($other->endedAt ?? INF));
            $most = max($most, count($running));
        }

        return $most;
    }

    private function consumer(): ConsumerProcess
    {
        return array_last($this->consumers) ?? throw new RuntimeException('No consumer was started.');
    }

    // Read from the container, so the journey holds one place fewer than the cap the reviewers are given.
    private function accountCap(): int
    {
        $cap = $this->parameterWith(SymfonyAiVendorServices::ACCOUNT_PARALLEL_CALLS, $this->environment());

        return is_int($cap) ? $cap : self::fail('the account cap is not a number');
    }

    // The semaphore VendorAccountLimit takes for the account, with its ceiling, so the places count against the reviewers' cap.
    private function takeAccountPlaces(int $places): void
    {
        $cap = $this->accountCap();
        $factory = $this->serviceWith(SemaphoreFactory::class, $this->environment());

        for ($place = 0; $place < $places; ++$place) {
            $semaphore = $factory->createSemaphore(VendorAccountLimit::semaphoreKey(Provider::Anthropic), $cap, ttlInSecond: 3600.0);
            self::assertTrue($semaphore->acquire(), 'the journey could not take a place of the account');
            $this->held[] = $semaphore;
        }
    }

    private function database(): InstanceDatabase
    {
        return InstanceDatabase::ofTheInstance();
    }

    /**
     * @param callable(): bool $condition
     */
    private function waitUntil(callable $condition, string $failure): void
    {
        $clock = new MonotonicClock();
        $until = $clock->now()->modify(sprintf('+%d seconds', (int) self::WAIT_SECONDS));

        while ($clock->now() < $until) {
            if ($condition()) {
                return;
            }

            $clock->sleep(0.05);
        }

        self::fail($failure);
    }

    private function waitForTheJudge(): void
    {
        $this->waitUntil(fn (): bool => $this->round === $this->database()->ledgerRows('judge_done'), 'round '.$this->round.' was not judged');
    }

    private function openRoundWithQueuedReviewers(): void
    {
        $this->openRound();

        // One message at a time, without the script, until two reviewers wait on the transport, so no reviewer runs before its case; a consumer at its limit may have left reviewers of an earlier round there.
        for ($step = 0; $step < 8 && 2 > $this->database()->queued(ReviewWithReviewer::class); ++$step) {
            $this->console(['messenger:consume', 'async', '--limit=1', '--time-limit=5'], [...$this->environment(), self::QUEUE_VARIABLE => self::SHARED_QUEUE]);
        }

        self::assertGreaterThanOrEqual(2, $this->database()->queued(ReviewWithReviewer::class));
    }

    /**
     * @param list<string> $options
     */
    private function consumeToTheLimit(array $options): void
    {
        $consumer = $this->consume(['--limit=1', ...$options]);

        self::assertNotNull($consumer->endedWithin(self::WAIT_SECONDS), 'the consumer did not stop at its limit');
        self::assertSame(0, $consumer->exitCode());
    }

    /**
     * @param list<ScriptedCall> $calls
     */
    private function killAsTheContainerStops(ConsumerProcess $consumer, array $calls): void
    {
        foreach ($calls as $call) {
            self::assertTrue($consumer->killWorker($call->pid, $call->processStart), 'the worker of call '.$call->number.' was not killed');
        }

        $consumer->kill();
    }

    /**
     * @param array<string,mixed> $data
     */
    private function event(string $name, array $data): string
    {
        return 'event: '.$name."\ndata: ".json_encode($data, JSON_THROW_ON_ERROR)."\n\n";
    }
}
