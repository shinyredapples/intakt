<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Tests\Journeys\ConcurrentConsumerJourneyTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Process\Process;

// The journey's own database step after an earlier run left a message on the database the test process names, because a SIGTERM or a message limit leaves one in var/ for the next single-file run, and a journey without a database of its own then fails its next quiet-queue wait.
#[CoversClass(ConcurrentConsumerJourneyTest::class)]
final class ConcurrentConsumerJourneyDatabaseTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';
    private const string VARIABLE = 'DATABASE_URL';

    private const string LOADED = 'SYMFONY_DOTENV_VARS';

    private string $earlier;

    private SavedVariable $before;

    private SavedVariable $loadedBefore;

    private string $journeyDirectory = '';

    public function testTheJourneyStartsOnAnEmptyQueueThoughAnEarlierRunLeftAMessageOnTheDatabaseOfTheTestProcess(): void
    {
        $this->anEarlierRunLeftAMessage();

        $queued = $this->journeyCalls(Closure::bind(function (): array {
            $this->createTheDatabase();

            return [$this->directory, $this->console(['dbal:run-sql', "SELECT 'queued:' || COUNT(*) FROM messenger_messages"], $this->environment())];
        }, $this->journey(), ConcurrentConsumerJourneyTest::class));

        self::assertStringContainsString('queued:0', $queued);
    }

    public function testItsTeardownKeepsADatabaseUrlThatDotenvLoadedWithoutExportingIt(): void
    {
        $loaded = SavedVariable::of(self::VARIABLE);
        putenv(self::VARIABLE);
        $_ENV[self::VARIABLE] = $_SERVER[self::VARIABLE] = 'sqlite:///:memory:';
        $harness = new self($this->name());

        try {
            $harness->setUp();
            $harness->named('sqlite:///:memory:?other=1');
            $harness->tearDown();
            $kept = [getenv(self::VARIABLE), $_ENV[self::VARIABLE] ?? null, $_SERVER[self::VARIABLE] ?? null];
        } finally {
            $loaded->restore();
        }

        self::assertSame([false, 'sqlite:///:memory:', 'sqlite:///:memory:'], $kept);
    }

    protected function setUp(): void
    {
        $this->earlier = sys_get_temp_dir().'/intakt-journey-earlier-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->earlier);
        $this->before = SavedVariable::of(self::VARIABLE);
        $this->loadedBefore = SavedVariable::of(self::LOADED);
    }

    protected function tearDown(): void
    {
        $this->before->restore();
        $this->loadedBefore->restore();
        new Filesystem()->remove(array_filter([$this->earlier, $this->journeyDirectory], static fn (string $folder): bool => '' !== $folder));
    }

    // Migrated and given a queued message, then named in the test process's own environment, which every process the journey starts inherits unless the journey names a database itself.
    private function anEarlierRunLeftAMessage(): void
    {
        $url = 'sqlite:///'.$this->earlier.'/data.db';
        new Process([PHP_BINARY, self::ROOT.'/bin/console', '--no-interaction', 'doctrine:migrations:migrate'], self::ROOT, [self::VARIABLE => $url])->mustRun();
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->earlier.'/data.db']);
        new DoctrineTransport(new Connection(['auto_setup' => false], $connection), new PhpSerializer())->send(new Envelope(new ReviewWithReviewer('earlier-reviewer')));
        $connection->close();
        $this->named($url);
    }

    // Also kept out of Dotenv's list of the names it loaded, because a console child would otherwise load .env's database over it, as it does for the one tests/bootstrap.php loaded.
    private function named(string $url): void
    {
        $this->set(self::VARIABLE, $url);
        $this->set(self::LOADED, implode(',', array_diff(explode(',', (string) $this->loadedBefore->exported()), [self::VARIABLE])));
    }

    private function set(string $name, string $value): void
    {
        putenv($name.'='.$value);
        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
    }

    private function journey(): ConcurrentConsumerJourneyTest
    {
        return new ConcurrentConsumerJourneyTest('testOneConcurrentConsumerOverlapsReviewersKeepsTheCapStopsAReviewerEndsWithinTheGraceAndIsStartedAgain');
    }

    /**
     * @param ?Closure(): array{string, string} $call
     */
    private function journeyCalls(?Closure $call): string
    {
        [$this->journeyDirectory, $output] = $call instanceof Closure ? $call() : self::fail('the journey method could not be bound');

        return $output;
    }
}
