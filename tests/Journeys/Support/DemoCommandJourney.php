<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// The install both intakt:demo journeys run on, kept in one place so they prove the command on the same database, sample project, scripted provider, review server and consumer.
abstract class DemoCommandJourney extends JourneyTestCase
{
    private const string ROOT = __DIR__.'/../../..';
    // Not a credential, because every model call of these journeys is answered by the scripted HTTP client.
    private const string PLACEHOLDER_KEY = 'journey-placeholder';
    // Two workers, because the sample panel has two reviewers.
    private const int CONCURRENCY = 2;
    private const float STOP_SECONDS = 30.0;

    private string $directory = '';

    private ?ReviewServer $server = null;

    private ?ConsumerProcess $consumer = null;

    final protected function createTheDatabase(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-journey-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);

        self::assertStringContainsString('[OK]', $this->console(['doctrine:migrations:migrate'], $this->environment()));
    }

    // Rebuilt again after the seed, because the sample project counts only in a container built after it was written.
    final protected function seedTheSampleProject(): void
    {
        $this->rebuildContainer($this->environment());
        $output = $this->console(['intakt:sample:seed', $this->sampleRepository(), $this->directory.'/intakt.yaml'], $this->environment());
        $this->rebuildContainer($this->environment());

        self::assertStringContainsString('Built the sample repository', $output);
    }

    final protected function scripts(): ScriptDirectory
    {
        return new ScriptDirectory($this->directory.'/scripts', new MonotonicClock());
    }

    final protected function startTheWorkers(): void
    {
        $this->server = ReviewServer::start($this->environment());
        $this->consumer = ConsumerProcess::startedIn(self::ROOT, ConsumerProcess::command(self::CONCURRENCY), [
            ...$this->environment(),
            'REVIEW_MCP_BASE_URL' => $this->server->address(),
        ]);
    }

    final protected function demo(float $seconds): Process
    {
        return new Process([PHP_BINARY, self::ROOT.'/bin/console', '--no-interaction', 'intakt:demo'], self::ROOT, [
            ...$this->environment(),
            'INTAKT_SAMPLE_REPOSITORY' => $this->sampleRepository(),
        ], null, $seconds);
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
