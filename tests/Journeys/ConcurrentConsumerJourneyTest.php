<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Closure;
use Doctrine\DBAL\Connection;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerRateLimited;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\SeedSampleProject\SampleProject;
use Intakt\Core\Review\UseCase\SeedSampleProject\SampleRepository;
use Intakt\Plugin\SymfonyAiVendor\Contract\SymfonyAiVendorServices;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Tests\Journeys\Support\CallRecords;
use Intakt\Tests\Journeys\Support\ConsumerProcess;
use Intakt\Tests\Journeys\Support\InstanceDatabase;
use Intakt\Tests\Journeys\Support\JourneyTestCase;
use Intakt\Tests\Journeys\Support\MonotonicSeconds;
use Intakt\Tests\Journeys\Support\ReviewServer;
use Intakt\Tests\Journeys\Support\ScriptDirectory;
use Intakt\Tests\Journeys\Support\ScriptedCall;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\SemaphoreInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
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
    // Ten seconds, so the losing reviewer is refused and queued again while the winning call still runs, and every step stays well within 120 seconds.
    private const float WEIGHT_SECONDS = 10.0;
    private const float WAIT_SECONDS = 90.0;
    private const float POLL_SECONDS = 0.2;
    private const float STOP_SECONDS = 30.0;
    private const string APPROVAL = '{"findings":[],"verdict":"approve","resolved":[],"follow_ups":[]}';

    private string $directory = '';

    private ?ReviewServer $server = null;

    private ?ConsumerProcess $consumer = null;

    public function testTwoReviewersOfOneRoundOverlapInOneConcurrentConsumerWhileTheAccountCapStillHolds(): void
    {
        $this->step('create the database', $this->createTheDatabase(...));
        $this->step('seed the sample project', $this->seedTheSampleProject(...));
        $scripts = $this->step('arm the scripted vendor', $this->armTheScriptedVendor(...));
        $app = $this->step('boot a kernel on the instance', $this->bootAKernelOnTheInstance(...));
        $this->step('start the review server', function (): void {
            $this->server = ReviewServer::start();
        });
        $this->step('start one concurrent consumer as the entrypoint does', $this->startTheConsumer(...));
        $this->step('let the consumer learn that a reviewer message does not batch', function () use ($app, $scripts): void {
            $this->runTheFirstRound($app, $scripts);
        });
        $this->step('two reviewers of one round overlap', function () use ($app, $scripts): void {
            $this->reviewersOfOneRoundOverlap($app, $scripts);
        });
        $this->step('a reviewer call over the account cap waits until a place is free', function () use ($app, $scripts): void {
            $this->holdTheAccountCap($app, $scripts);
        });
    }

    protected function tearDown(): void
    {
        $this->stopTheConsumer();
        $this->server?->stop();

        if ('' !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
    }

    protected function journey(): string
    {
        return 'two reviewers in one concurrent consumer';
    }

    private function createTheDatabase(): void
    {
        self::assertStringContainsString('[OK]', $this->console(['doctrine:migrations:migrate']));
    }

    // Rebuilt again after the seed, because the sample project counts only in a container built after it was written.
    private function seedTheSampleProject(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-journey-'.bin2hex(random_bytes(6));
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
        return ['ANTHROPIC_API_KEY' => self::PLACEHOLDER_KEY, 'INTAKT_CONFIG' => $this->configuration()];
    }

    private function configuration(): string
    {
        return $this->directory.'/intakt.yaml';
    }

    // Armed once, before any worker starts, because each worker keeps the script it reads first.
    private function armTheScriptedVendor(): ScriptDirectory
    {
        $scripts = new ScriptDirectory($this->scriptPath(), new MonotonicClock());
        $scripts->arm(self::WEIGHT_SECONDS, [$this->approvingAnswer()]);

        return $scripts;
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

    // The browser's container is the test container, so the journey reaches the bus, the semaphores and the database connection it needs.
    private function bootAKernelOnTheInstance(): TestContainer
    {
        $container = $this->dashboardWith($this->environment())->getContainer();

        return $container instanceof TestContainer ? $container : self::fail('the kernel of the journey has no test container');
    }

    // On the instance's queue, with the review server's address, because each reviewer lists its tools there before its model call.
    private function startTheConsumer(): void
    {
        $server = $this->server ?? self::fail('the review server did not start');

        $this->consumer = ConsumerProcess::startedIn(self::ROOT, self::CONCURRENCY, [
            ...$this->environment(),
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default',
            'INTAKT_JOURNEY_SCRIPTS' => $this->scriptPath(),
            'REVIEW_MCP_BASE_URL' => $server->address(),
        ]);
    }

    // Messenger runs the first message of a class alone until it knows the class does not batch, so the reviewers of the consumer's first round run one after the other.
    private function runTheFirstRound(TestContainer $app, ScriptDirectory $scripts): void
    {
        $this->openRound($app);
        $calls = $this->endedCalls($scripts, 2);

        self::assertCount(2, $calls);
    }

    // Number null, so each round is the change's next one.
    private function openRound(TestContainer $app): string
    {
        $round = new RequestedRound(SampleRepository::BRANCH, null, new ChangeSource($this->directory.'/sample', SampleRepository::BASE));
        $bus = $app->get(MessageBusInterface::class);
        $id = $bus->dispatch(new StartReview(SampleProject::NAME, SampleProject::TASK, $round))->last(HandledStamp::class)?->getResult();

        return is_string($id) ? $id : self::fail('the review start returned no round id');
    }

    /**
     * @return list<ScriptedCall>
     */
    private function endedCalls(ScriptDirectory $scripts, int $count): array
    {
        $this->waitUntil(static fn (): bool => $count === count(array_filter($scripts->calls(), static fn (ScriptedCall $call): bool => null !== $call->endedAt)), sprintf('%d ended model calls', $count), $scripts);

        return $scripts->calls();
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

    private function reviewersOfOneRoundOverlap(TestContainer $app, ScriptDirectory $scripts): void
    {
        $before = count($scripts->calls());
        $this->openRound($app);
        $calls = array_slice($this->endedCalls($scripts, $before + 2), $before);
        $round = new CallRecords($calls);
        $recorded = json_encode($calls, JSON_THROW_ON_ERROR);

        self::assertSame(2, $round->count(), $recorded);
        self::assertSame(2, $round->mostAtOnce(), 'the two reviewers of one round did not run at the same time: '.$recorded);
        self::assertSame(2, $round->processes(), 'the two reviewers did not run in two workers: '.$recorded);
    }

    // Every place but one held by the journey, so the two reviewers compete for the last one; whichever wins, the other is refused and queued again while the winning call runs for the script's weight.
    private function holdTheAccountCap(TestContainer $app, ScriptDirectory $scripts): void
    {
        $held = $this->allPlacesButOne($app);
        $database = $this->instanceDatabase($app);
        $before = count($scripts->calls());

        try {
            $round = $this->openRound($app);
            $this->waitUntil(fn (): bool => count($scripts->calls()) > $before && $this->aReviewerOfTheRoundWasRefused($app, $database, $round), 'one call started and one reviewer of this round queued again', $scripts);
            $whileHeld = array_slice($scripts->calls(), $before);

            self::assertCount(1, $whileHeld, 'a second call started while every place but one was held');
            self::assertNull($whileHeld[0]->endedAt, 'the winning call ended before the refused reviewer was seen queued again, so the weight is too short to show the wait');

            [$first, $second] = array_slice($this->endedCalls($scripts, $before + 2), $before);
        } finally {
            array_walk($held, static fn (SemaphoreInterface $place): null => $place->release());
        }

        self::assertGreaterThanOrEqual($first->endedAt, $second->startedAt, 'the call over the cap started before the winning call ended');
    }

    // A ReviewerRateLimited comes from a busy account or from the provider's rate limit, and the scripted vendor never limits; the caller also sees only the winning call started, so the refused reviewer made no call of its own.
    private function aReviewerOfTheRoundWasRefused(TestContainer $app, InstanceDatabase $database, string $round): bool
    {
        foreach ($this->reviewersOf($app, $round) as $reviewer) {
            if ($database->retriedAfter(new ReviewWithReviewer($reviewer), ReviewerRateLimited::class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function reviewersOf(TestContainer $app, string $round): array
    {
        $ids = $app->get(Connection::class)->fetchFirstColumn('SELECT id FROM round_reviewer WHERE round_id = ?', [Uuid::fromString($round)], [UuidType::NAME]);

        return array_map(static fn (mixed $id): string => is_string($id) ? Uuid::fromString($id)->toRfc4122() : self::fail('a reviewer of the round has no id'), $ids);
    }

    // Each place already held is released before a failed acquire fails the step, so a broken run never keeps the account's places filled until their TTL ends.
    /**
     * @return list<SemaphoreInterface>
     */
    private function allPlacesButOne(TestContainer $app): array
    {
        $cap = $app->getParameter(SymfonyAiVendorServices::ACCOUNT_PARALLEL_CALLS);
        $semaphores = $app->get(SemaphoreFactory::class);
        $held = [];

        for ($place = 1; $place < $cap; ++$place) {
            $semaphore = $semaphores->createSemaphore(VendorAccountLimit::semaphoreKey(Provider::Anthropic), $cap);

            if (!$semaphore->acquire()) {
                array_walk($held, static fn (SemaphoreInterface $place): null => $place->release());
                self::fail('the journey could not hold a place of the account semaphore');
            }

            $held[] = $semaphore;
        }

        return $held;
    }

    private function instanceDatabase(TestContainer $app): InstanceDatabase
    {
        $path = $app->get(Connection::class)->getParams()['path'] ?? null;

        return InstanceDatabase::at(is_string($path) ? $path : self::fail('the instance database is no SQLite file'), $app->get(SerializerInterface::class));
    }

    // Stopped as an install stops it, killed only when it outlives the wait, because a process left behind fails the journeys gate.
    private function stopTheConsumer(): void
    {
        if (!$this->consumer instanceof ConsumerProcess) {
            return;
        }

        $this->consumer->signal(SIGTERM);

        if (null === $this->consumer->endedWithin(self::STOP_SECONDS)) {
            $this->consumer->signal(SIGKILL);
        }
    }
}
