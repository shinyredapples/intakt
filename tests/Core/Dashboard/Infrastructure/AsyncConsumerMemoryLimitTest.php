<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Doctrine\DBAL\Connection as Dbal;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoRun;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Process\Process;

// Runs the entrypoint's own async function against a real transport, because only a real consume shows which messages a consumer that ends on its memory limit leaves hidden.
#[CoversNothing]
final class AsyncConsumerMemoryLimitTest extends TestCase
{
    private const int MESSAGES = 3;

    private string $database;

    public function testAConsumerEndedByItsMemoryLimitLeavesNoMessageItNeverStartedHidden(): void
    {
        $root = dirname(__DIR__, 4);
        $dbal = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->database]);
        $transport = new DoctrineTransport(new Connection(['redeliver_timeout' => 5400], $dbal), new PhpSerializer());

        for ($number = 0; $number < self::MESSAGES; ++$number) {
            $transport->send(new Envelope(new PlayDemoRun('')));
        }

        $found = preg_match('/^async\(\) \{\n.*?^\}/ms', (string) file_get_contents($root.'/docker/entrypoint.sh'), $async);
        self::assertSame(1, $found);

        new Process(['bash', '-c', $async[0]."\nasync"], $root, [
            'MESSENGER_CONSUMERS' => '3',
            'WORKER_MEMORY_CEILING_MB' => '1',
            'DATABASE_URL' => 'sqlite:///'.$this->database,
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default',
            'INTAKT_LOG_LEVEL' => 'error',
            'INTAKT_TEST_LOG_RECORDS' => '',
        ], null, 30)->mustRun();

        self::assertSame([], $this->hiddenMessages($dbal));
    }

    protected function setUp(): void
    {
        $this->database = (string) tempnam(sys_get_temp_dir(), 'consume-memory-');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->database);
    }

    /**
     * @return list<mixed>
     */
    private function hiddenMessages(Dbal $dbal): array
    {
        return $dbal->fetchFirstColumn('SELECT id FROM messenger_messages WHERE delivered_at IS NOT NULL AND queue_name = ?', ['default']);
    }
}
