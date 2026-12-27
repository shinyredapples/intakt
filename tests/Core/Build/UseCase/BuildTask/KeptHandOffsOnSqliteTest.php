<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\KeptHandOffs;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Memory\Contract\HandOffNote;
use Intakt\Core\Memory\Domain\HandOffNoteRecord;
use Intakt\Core\Memory\Infrastructure\StoredHandOffNotes;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Bridge\Doctrine\DoctrineDbalMessageStore;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[Group('persistence')]
#[CoversClass(KeptHandOffs::class)]
#[CoversClass(StoredHandOffNotes::class)]
#[CoversClass(HandOffNote::class)]
#[CoversClass(HandOffNoteRecord::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(BuildJobOutcome::class)]
final class KeptHandOffsOnSqliteTest extends KernelTestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private InMemoryMessageStore $conversations;

    private Connection $connection;

    private KeptHandOffs $handOffs;

    public function testANoteIsReadBackForItsOwnProjectAndTaskOnly(): void
    {
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('Next: the test.'));

        self::assertSame('Next: the test.', $this->handOffs->of($this->buildRun())?->conversation);
        self::assertNull($this->handOffs->of($this->buildRun(task: 43)));
        self::assertNull($this->handOffs->of($this->buildRun('other')));
    }

    public function testTheNoteOfAReworkNamesItsOpenFindingsAndThePushedHead(): void
    {
        $finding = new Finding('F1', Severity::P1, 'src/A.php', 3, null, "The NUL \0 is lost.", FixableBy::Developer, false, null, null);
        $run = new BuildRun('acme', 42, 'a run', new Rework([$finding], null, ''));

        $this->handOffs->keep($run, 'feat/42', $this->stopped('')->pushedAt(self::HEAD));

        $kept = $this->handOffs->of($run);
        self::assertSame("The build of issue 42 stopped at a usage limit of the account it ran on.\nDone: its commits are pushed, the branch feat/42 is at ".self::HEAD.".\nLeft: what the task asks and the branch does not hold yet, and the pull request text.\nOpen findings: \n\n".$finding->listEntry(), $kept?->note);
        self::assertSame('', $kept->conversation);
    }

    public function testANewNoteTakesThePlaceOfTheTasksEarlierOneAndADroppedOneIsGone(): void
    {
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('First.'));
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('Second.'));

        self::assertSame('Second.', $this->handOffs->of($this->buildRun())?->conversation);

        $this->handOffs->drop($this->buildRun());

        self::assertNull($this->handOffs->of($this->buildRun()));
    }

    public function testAConversationIsStoredWithoutTheSecretsItRepeats(): void
    {
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('The key is ghp_'.str_repeat('a', 24).'.'));

        self::assertSame('The key is '.Redaction::MARKER.'.', $this->handOffs->of($this->buildRun())?->conversation);
    }

    public function testANoteWhoseConversationTheRetentionDeletedStandsAlone(): void
    {
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('Next: the test.'));
        $this->conversations->reset();

        $kept = $this->handOffs->of($this->buildRun());

        self::assertSame('', $kept?->conversation);
        self::assertStringContainsString('it pushed no commit before it stopped', $kept->note);
    }

    public function testARowOfAnotherShapeIsNoNote(): void
    {
        $this->connection->insert(HandOffNoteRecord::TABLE, ['project' => 'acme', 'task' => 42, 'note' => '"A note."', 'conversation' => 'no id']);

        self::assertNull($this->handOffs->of($this->buildRun()));
    }

    public function testAStoreThatFailsIsLoggedAndTheHandOffStillGoesToTheNextSession(): void
    {
        $this->connection->executeStatement('DROP TABLE '.HandOffNoteRecord::TABLE);
        $logger = new BufferingLogger();
        $handOffs = $this->loggingTo($logger);

        $kept = $handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('Next: the test.')->pushedAt(self::HEAD));
        $handOffs->drop($this->buildRun());

        self::assertSame('Next: the test.', $kept->conversation);
        self::assertStringContainsString('the branch feat/42 is at '.self::HEAD, $kept->note);
        self::assertNull($handOffs->of($this->buildRun()));
        self::assertSame(['error', 'error', 'error'], array_column($logger->cleanLogs(), 0));
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testAConversationTheRealStoreCannotReadIsLoggedAndOneItNoLongerHoldsLeavesTheNote(): void
    {
        $logger = new BufferingLogger();
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $store = new DoctrineDbalMessageStore('conversation', $database);
        $store->setup();
        $handOffs = $this->loggingTo($logger, $store);
        $handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('Next: the test.'));

        foreach (['no JSON', '[]'] as $malformed) {
            self::assertSame(1, $database->executeStatement('UPDATE conversation SET messages = ?', [$malformed]));
            self::assertNull($handOffs->of($this->buildRun()));
        }

        self::assertCount(2, $logger->cleanLogs());
        $database->executeStatement('DELETE FROM conversation');
        self::assertSame('', $handOffs->of($this->buildRun())?->conversation);
    }

    protected function setUp(): void
    {
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->conversations = new InMemoryMessageStore();
        $this->handOffs = $this->loggingTo(new NullLogger());
    }

    private function loggingTo(LoggerInterface $logger, ?MessageStoreInterface $conversations = null): KeptHandOffs
    {
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnCallback(static fn (string $text): string => new Redaction()->redact($text));

        return new KeptHandOffs(new StoredHandOffNotes($this->connection), $conversations ?? $this->conversations, $redactor, $logger);
    }

    private function buildRun(string $project = 'acme', int $task = 42): BuildRun
    {
        return new BuildRun($project, $task, 'a run');
    }

    private function stopped(string $said): BuildJobOutcome
    {
        return new BuildJobOutcome(BuildVerdict::NoCommits)->limitedBy(new AccountLimit(null, $said));
    }
}
