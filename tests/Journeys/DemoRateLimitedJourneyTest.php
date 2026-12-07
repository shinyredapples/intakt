<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\DemoReviewCommand;
use Intakt\Tests\Journeys\Support\ConsumerProcess;
use Intakt\Tests\Journeys\Support\JourneyTestCase;
use Intakt\Tests\Journeys\Support\MonotonicSeconds;
use Intakt\Tests\Journeys\Support\ReviewServer;
use Intakt\Tests\Journeys\Support\ScriptDirectory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// The demo as a visitor runs it: its own console process on SQLite, a consumer that reviews, and every model call answered with a 429 that asks for five minutes.
#[CoversNothing]
#[Group('journeys')]
final class DemoRateLimitedJourneyTest extends JourneyTestCase
{
    private const string ROOT = __DIR__.'/../..';
    // Not a credential, because every model call of this journey is answered by the scripted HTTP client.
    private const string PLACEHOLDER_KEY = 'journey-placeholder';
    private const int CONCURRENCY = 2;
    private const string RETRY_AFTER_SECONDS = '300';
    // Well under the provider's five minutes, and still room for a cold container of the console and the consumer.
    private const float DEMO_SECONDS = 60.0;
    private const float STOP_SECONDS = 30.0;

    private string $directory = '';

    private ?ReviewServer $server = null;

    private ?ConsumerProcess $consumer = null;

    public function testADemoWhoseProviderAnswers429EndsWithTheBusyMessageAndExit1WellBeforeTheProvidersWait(): void
    {
        $this->step('create the database', $this->createTheDatabase(...));
        $this->step('seed the sample project', $this->seedTheSampleProject(...));
        $scripts = $this->step('arm a provider that answers every call with a 429', $this->armTheRateLimitedProvider(...));
        $this->step('start the review server and one consumer', $this->startTheWorkers(...));
        $demo = $this->step('run the demo', $this->runTheDemo(...));

        self::assertSame(Command::FAILURE, $demo['exit'], $demo['output']);
        self::assertStringContainsString(DemoReviewCommand::PROVIDER_BUSY, preg_replace('/\s+/', ' ', $demo['output']) ?? '');
        self::assertStringNotContainsString('Open the review', $demo['output']);
        self::assertLessThan(self::DEMO_SECONDS, $demo['seconds']);
        self::assertNotSame([], $scripts->calls(), 'the provider was never called, so no 429 reached the reviewer');
    }

    protected function tearDown(): void
    {
        if ($this->consumer instanceof ConsumerProcess && $this->consumer->isRunning()) {
            $this->consumer->signal(SIGTERM);

            if (null === $this->consumer->endedWithin(self::STOP_SECONDS)) {
                $this->consumer->signal(SIGKILL);
            }
        }

        $this->server?->stop();

        if ('' !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
    }

    protected function journey(): string
    {
        return 'a demo whose provider is rate-limited';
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
        $output = $this->console(['intakt:sample:seed', $this->sampleRepository(), $this->directory.'/intakt.yaml'], $this->environment());
        $this->rebuildContainer($this->environment());

        self::assertStringContainsString('Built the sample repository', $output);
    }

    private function armTheRateLimitedProvider(): ScriptDirectory
    {
        $scripts = new ScriptDirectory($this->directory.'/scripts', new MonotonicClock());
        $body = json_encode(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'Number of requests has exceeded your rate limit.']], JSON_THROW_ON_ERROR);
        $scripts->arm(0.0, [['content_type' => 'application/json', 'body' => $body, 'status' => 429, 'retry_after' => self::RETRY_AFTER_SECONDS]]);

        return $scripts;
    }

    private function startTheWorkers(): void
    {
        $this->server = ReviewServer::start($this->environment());
        $this->consumer = ConsumerProcess::startedIn(self::ROOT, ConsumerProcess::command(self::CONCURRENCY), [
            ...$this->environment(),
            'REVIEW_MCP_BASE_URL' => $this->server->address(),
        ]);
    }

    /**
     * @return array{exit: ?int, output: string, seconds: float}
     */
    private function runTheDemo(): array
    {
        $demo = new Process([PHP_BINARY, self::ROOT.'/bin/console', '--no-interaction', 'intakt:demo'], self::ROOT, [
            ...$this->environment(),
            'INTAKT_SAMPLE_REPOSITORY' => $this->sampleRepository(),
        ], null, self::DEMO_SECONDS * 2);
        $started = MonotonicSeconds::now();
        $demo->run();

        return ['exit' => $demo->getExitCode(), 'output' => $demo->getOutput().$demo->getErrorOutput(), 'seconds' => MonotonicSeconds::now() - $started];
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return [
            'ANTHROPIC_API_KEY' => self::PLACEHOLDER_KEY,
            'INTAKT_CONFIG' => $this->directory.'/intakt.yaml',
            'DATABASE_URL' => 'sqlite:///'.$this->directory.'/data.db',
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default',
            'INTAKT_JOURNEY_SCRIPTS' => $this->directory.'/scripts',
        ];
    }

    private function sampleRepository(): string
    {
        return $this->directory.'/sample';
    }
}
