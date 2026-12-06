<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(QueueReadHook::class)]
final class QueueReadHookTest extends TestCase
{
    private string $file;

    private Connection $other;

    /**
     * @var list<string>
     */
    private array $seen = [];

    public function testAPresenceQueryThatFindsAMessageRunsTheHookBeforeTheReaderGetsTheAnswer(): void
    {
        $this->other->insert('messenger_messages', ['body' => 'a message']);

        $answer = $this->watched()->fetchOne(QueueReadHook::PRESENCE_QUERY, ['default']);

        self::assertSame([1, ['hook ran'], []], [$answer, $this->seen, $this->other->fetchFirstColumn('SELECT body FROM messenger_messages')]);
    }

    public function testAPresenceQueryOfAnEmptyQueueLeavesTheHookAlone(): void
    {
        $answer = $this->watched()->fetchOne(QueueReadHook::PRESENCE_QUERY, ['default']);

        self::assertSame([false, []], [$answer, $this->seen]);
    }

    public function testACountOfAnEmptyQueueLeavesTheHookAlone(): void
    {
        $answer = $this->watched()->fetchOne('SELECT COUNT(*) FROM messenger_messages');

        self::assertSame([0, []], [$answer, $this->seen]);
    }

    public function testAnotherReadOfTheQueueThatFindsAMessageLeavesTheHookAlone(): void
    {
        $this->other->insert('messenger_messages', ['body' => 'a message']);

        $answer = $this->watched()->fetchOne('SELECT body FROM messenger_messages WHERE queue_name = ?', ['default']);

        self::assertSame(['a message', []], [$answer, $this->seen]);
    }

    // In its own process with an InstanceDatabase that has no presence query, as on a main that predates it, because the forced-order tests run there with only the hook added and must meet the worker's write lock, not a missing constant.
    #[RunInSeparateProcess]
    public function testTheHookNeedsNothingFromTheInstanceDatabaseSoAnOpeningStillMeetsTheWorkersWriteLock(): void
    {
        class_alias(new class {}::class, InstanceDatabase::class);
        $journey = $this->watched();
        $this->other->beginTransaction();
        $this->other->insert('messenger_messages', ['body' => 'the worker writes']);
        $journey->beginTransaction();
        $journey->fetchOne('SELECT COUNT(*) FROM messenger_messages');

        try {
            $journey->insert('messenger_messages', ['body' => 'the opening writes']);
            self::fail('the opening did not meet the worker\'s write lock');
        } catch (LockWaitTimeoutException) {
            self::assertSame([], $this->seen);
        } finally {
            $journey->rollBack();
            $this->other->rollBack();
            $journey->close();
        }
    }

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir().'/intakt-queue-read-hook-'.bin2hex(random_bytes(6)).'.db';
        $this->other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
        $this->other->executeStatement("CREATE TABLE messenger_messages (body TEXT NOT NULL, queue_name TEXT NOT NULL DEFAULT 'default')");
    }

    protected function tearDown(): void
    {
        $this->other->close();
        new Filesystem()->remove($this->file);
    }

    // The hook deletes through another connection, as a worker acks, so a read whose lock were still held would make it wait.
    private function watched(): Connection
    {
        $hook = new QueueReadHook(function (): void {
            $this->other->executeStatement('DELETE FROM messenger_messages');
            $this->seen[] = 'hook ran';
        });

        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file], new Configuration()->setMiddlewares([$hook]));
    }
}
