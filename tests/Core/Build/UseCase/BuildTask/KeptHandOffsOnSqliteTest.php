<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\HandOff;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\KeptHandOffs;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Memory\Contract\HandOffNote;
use Intakt\Core\Memory\Domain\HandOffNoteRecord;
use Intakt\Core\Memory\Infrastructure\StoredHandOffNotes;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Agent\Bridge\Doctrine\DoctrineDbalMessageStore;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Uid\UuidV7;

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

    private const string OTHER_HEAD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private InMemoryMessageStore $conversations;

    private Connection $connection;

    private InMemoryLedger $ledger;

    private KeptHandOffs $handOffs;

    public function testANoteIsNotReadForAnotherProjectOrTask(): void
    {
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('Next: the test.'));

        self::assertNull($this->handOffs->of($this->buildRun(task: 43)));
        self::assertNull($this->handOffs->of($this->buildRun('other')));
    }

    public function testARunThatStartsAtTheNotesPushedHeadIsGivenTheNoteAndOneAtAnotherHeadIsNot(): void
    {
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('Next: the test.')->pushedAt(self::OTHER_HEAD));

        self::assertNull($this->handOffs->of($this->buildRun()));
        self::assertSame('Next: the test.', $this->handOffs->of($this->buildRun()->startingAt(self::OTHER_HEAD))?->conversation);
    }

    public function testTheConversationOfANoteForAnotherHeadIsNotLoaded(): void
    {
        $conversations = self::createStub(MessageStoreInterface::class);
        $conversations->method('load')->willThrowException(new RuntimeException('loaded'));
        $logger = new BufferingLogger();
        $handOffs = $this->loggingTo($logger, $conversations);
        $handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('')->pushedAt(self::OTHER_HEAD));

        self::assertNull($handOffs->of($this->buildRun()));
        self::assertSame([], $logger->cleanLogs());
    }

    public function testAnUnconfirmedPushIsStoredForItsOwnHeadAndNotForTheOneAnEarlierSessionPushed(): void
    {
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('')->pushedAt(self::HEAD)->withoutAConfirmedPush('not recorded', self::OTHER_HEAD));

        self::assertNull($this->handOffs->of($this->buildRun()));
        self::assertInstanceOf(HandOff::class, $this->handOffs->of($this->buildRun()->startingAt(self::OTHER_HEAD)));
    }

    public function testWorkRefusedBeforeItsPushIsStoredForTheHeadTheBranchStillHas(): void
    {
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('')->pushedAt(self::OTHER_HEAD)->withoutAConfirmedPush('refused'));

        self::assertNull($this->handOffs->of($this->buildRun()));
        self::assertInstanceOf(HandOff::class, $this->handOffs->of($this->buildRun()->startingAt(self::OTHER_HEAD)));
    }

    public function testANoteWithoutAHeadIsGivenToNoRun(): void
    {
        $unread = $this->buildRun()->startingAt(null);
        $this->handOffs->keep($unread, 'feat/42', $this->stopped('Next: the test.'));

        self::assertSame([null, null], [$this->handOffs->of($unread), $this->handOffs->of($this->buildRun())]);
    }

    public function testTheNoteOfAReworkNamesItsOpenFindingsAndThePushedHead(): void
    {
        $finding = new Finding('F1', Severity::P1, 'src/A.php', 3, null, "The NUL \0 is lost.", FixableBy::Developer, false, null, null);
        $run = new BuildRun('acme', 42, 'a run', new Rework([$finding], null, ''), startHead: self::HEAD);

        $this->handOffs->keep($run, 'feat/42', $this->stopped('')->pushedAt(self::HEAD));

        $kept = $this->handOffs->of($run);
        self::assertSame("The build of issue 42 stopped at a usage limit of the account it ran on.\nDone: its commits are pushed, the branch feat/42 is at ".self::HEAD.".\nLeft: what the task asks and the branch does not hold yet, and the pull request text.\nOpen findings: \n\n".$finding->listEntry(), $kept?->note);
        self::assertSame('', $kept->conversation);
    }

    public function testALaterReworkIsGivenItsOwnOpenFindingsAndNotThoseOfTheReworkThatStopped(): void
    {
        [$old, $new] = [$this->finding('F1', "The old one.\n\nIt has two paragraphs."), $this->finding('F2', 'The new one.')];
        $kept = $this->handOffs->keep($this->rework($old), 'feat/42', $this->stopped('Next: the test.')->pushedAt(self::HEAD));

        $given = $this->handOffs->of($this->rework($new));

        self::assertStringEndsWith("\nOpen findings: \n\n".$old->listEntry(), $kept->note);
        self::assertSame(str_replace($old->listEntry(), $new->listEntry(), $kept->note), $given?->note);
        self::assertSame('Next: the test.', $given->conversation);
    }

    public function testALaterReworkWithoutFindingsIsToldOfNoneAfterAReworkThatHadSome(): void
    {
        $this->handOffs->keep($this->rework($this->finding('F1', 'The old one.')), 'feat/42', $this->stopped('')->pushedAt(self::HEAD));

        self::assertStringEndsWith("and the pull request text.\nOpen findings: none.", (string) $this->handOffs->of($this->rework())?->note);
    }

    public function testAReworkIsGivenItsFindingsAfterABuildThatHadNone(): void
    {
        $finding = $this->finding('F1', 'The new one.');
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('')->pushedAt(self::HEAD));

        self::assertStringEndsWith("and the pull request text.\nOpen findings: \n\n".$finding->listEntry(), (string) $this->handOffs->of($this->rework($finding))?->note);
    }

    public function testTheOpenFindingsOfAReworkAreNotStoredWithItsNote(): void
    {
        $this->handOffs->keep($this->rework($this->finding('F1', 'The old one.')), 'feat/42', $this->stopped('')->pushedAt(self::HEAD));

        self::assertStringEndsWith('and the pull request text.', (string) new StoredHandOffNotes($this->connection)->of('acme', 42)?->text);
    }

    public function testANoteStoredWithItsFindingsKeepsItsProgressAndLosesThem(): void
    {
        $old = $this->finding('F1', "The old one.\n\nOpen findings: quoted from a file.");
        $new = $this->finding('F2', 'The new one.');
        new StoredHandOffNotes($this->connection)->keep(new HandOffNote('acme', 42, "Done: a commit.\nOpen findings: \n\n".$old->listEntry(), new UuidV7(), 0, self::HEAD));

        self::assertSame("Done: a commit.\nOpen findings: \n\n".$new->listEntry(), $this->handOffs->of($this->rework($new))?->note);
    }

    public function testAConversationIsStoredWithoutTheSecretsItRepeats(): void
    {
        $this->handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('The key is ghp_'.str_repeat('a', 24).'.'));

        self::assertSame('The key is '.Redaction::MARKER.'.', $this->handOffs->of($this->buildRun())?->conversation);
    }

    public function testARowOfAnotherShapeIsNoNote(): void
    {
        $this->connection->insert(HandOffNoteRecord::TABLE, ['project' => HandOffNoteRecord::projectKey('acme'), 'task' => 42, 'note' => '{"text":"A note.","head":"'.self::HEAD.'"}', 'conversation' => 'no id', 'run_number' => 0]);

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
    }

    public function testTheHandOffAndTheOutcomeOutliveAStoreAndALoggerThatFailTogether(): void
    {
        $this->connection->executeStatement('DROP TABLE '.HandOffNoteRecord::TABLE);
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new RuntimeException('no space left on device'));
        $handOffs = $this->loggingTo($logger);
        $this->expectErrorLog();

        $kept = $handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('Next: the test.'));
        $handOffs->drop($this->buildRun());

        self::assertSame('Next: the test.', $kept->conversation);
    }

    public function testARunThatStartedEarlierNeitherReplacesNorDropsTheNoteOfALaterOne(): void
    {
        [$older, $newer] = [$this->startedRun('z'), $this->startedRun('a')];
        $this->handOffs->keep($newer, 'feat/42', $this->stopped('Newer.'));

        $this->handOffs->keep($older, 'old/42', $this->stopped('Older.'));
        $this->handOffs->drop($older);

        self::assertSame('Newer.', $this->handOffs->of($newer)?->conversation);
    }

    public function testARunReplacesAndDropsTheNoteOfAnEarlierRunAndItsOwn(): void
    {
        [$older, $newer] = [$this->startedRun('z'), $this->startedRun('a')];

        foreach ([$older, $newer, $newer] as $at => $run) {
            $this->handOffs->keep($run, 'feat/42', $this->stopped("Stop {$at}."));
            self::assertSame("Stop {$at}.", $this->handOffs->of($run)?->conversation);
        }

        $this->handOffs->drop($newer);
        self::assertNull($this->handOffs->of($newer));
    }

    public function testARunDropsTheNoteOfAnEarlierRun(): void
    {
        [$older, $newer] = [$this->startedRun('z'), $this->startedRun('a')];
        $this->handOffs->keep($older, 'feat/42', $this->stopped('Older.'));

        $this->handOffs->drop($newer);

        self::assertNull($this->handOffs->of($newer));
    }

    public function testAnEarlierRunBringsNoNoteBackAfterALaterRunKeptAndDroppedOne(): void
    {
        [$older, $newer] = [$this->startedRun('z'), $this->startedRun('a')];
        $this->handOffs->keep($newer, 'feat/42', $this->stopped('Newer.'));
        $this->handOffs->drop($newer);

        $this->handOffs->keep($older, 'feat/42', $this->stopped('Older.'));

        self::assertNull($this->handOffs->of($newer));
    }

    public function testAnEarlierRunLeavesNoNoteAfterALaterRunFinishedWithoutEverKeepingOne(): void
    {
        [$older, $newer] = [$this->startedRun('z'), $this->startedRun('a')];
        $this->handOffs->drop($newer);

        $this->handOffs->keep($older, 'feat/42', $this->stopped('Older.'));

        self::assertNull($this->handOffs->of($newer));
    }

    public function testARunThatStartedAfterTheOneThatDroppedTheNoteKeepsItsOwn(): void
    {
        [$older, $newer] = [$this->startedRun('z'), $this->startedRun('a')];
        $this->handOffs->drop($older);

        $this->handOffs->keep($newer, 'feat/42', $this->stopped('Newer.'));

        self::assertSame('Newer.', $this->handOffs->of($newer)?->conversation);
    }

    #[TestWith([0, 'other', 'mine'], 'an earlier run keeps a note')]
    #[TestWith([0, null, 'mine'], 'an earlier run drops the note')]
    #[TestWith([2, 'other', 'other'], 'a later run keeps a note')]
    #[TestWith([2, null, null], 'a later run drops the note')]
    public function testTheLaterRunDecidesWhenAnotherRunWritesBetweenTheUpdateAndTheInsert(int $otherRun, ?string $otherNote, ?string $left): void
    {
        $notes = new StoredHandOffNotes($this->connection);
        $racing = self::createStub(Connection::class);
        $racing->method('executeStatement')->willReturnCallback($this->connection->executeStatement(...));
        $racing->method('fetchAssociative')->willReturnCallback($this->connection->fetchAssociative(...));
        $racing->method('fetchOne')->willReturnCallback($this->connection->fetchOne(...));
        $racing->method('insert')->willReturnCallback(function () use ($notes, $otherRun, $otherNote): int|string {
            null === $otherNote ? $notes->drop('acme', 42, $otherRun) : $notes->keep(new HandOffNote('acme', 42, $otherNote, new UuidV7(), $otherRun));

            return $this->connection->insert(HandOffNoteRecord::TABLE, ['project' => HandOffNoteRecord::projectKey('acme'), 'task' => 42, 'note' => '"mine"', 'conversation' => new UuidV7(), 'run_number' => 1]);
        });

        new StoredHandOffNotes($racing)->keep(new HandOffNote('acme', 42, 'mine', new UuidV7(), 1));

        self::assertSame($left, $notes->of('acme', 42)?->text);
    }

    public function testAConversationTheRealStoreCannotReadIsLoggedAndOneItNoLongerHoldsLeavesTheNote(): void
    {
        $logger = new BufferingLogger();
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $store = new DoctrineDbalMessageStore('conversation', $database);
        $store->setup();
        $handOffs = $this->loggingTo($logger, $store);
        $handOffs->keep($this->buildRun(), 'feat/42', $this->stopped('Next: the test.'));

        foreach (["REPLACE(messages, id, 'bad')", "'no JSON'", "'[]'"] as $malformed) {
            self::assertSame(1, $database->executeStatement("UPDATE conversation SET messages = {$malformed}"));
            self::assertNull($handOffs->of($this->buildRun()));
        }

        self::assertCount(3, $logger->cleanLogs());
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
        $this->ledger = new InMemoryLedger();
        $this->handOffs = $this->loggingTo(new NullLogger());
    }

    private function loggingTo(LoggerInterface $logger, ?MessageStoreInterface $conversations = null): KeptHandOffs
    {
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnCallback(static fn (string $text): string => new Redaction()->redact($text));

        return new KeptHandOffs(new StoredHandOffNotes($this->connection), $conversations ?? $this->conversations, $redactor, $this->ledger, $logger);
    }

    private function startedRun(string $id): BuildRun
    {
        $run = new BuildRun('acme', 42, $id, startHead: self::HEAD);
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, $run->stepPayload(EndedStep::of(BuildStep::Task, null))))->succeeded());

        return $run;
    }

    private function buildRun(string $project = 'acme', int $task = 42): BuildRun
    {
        return new BuildRun($project, $task, 'a run', startHead: self::HEAD);
    }

    private function rework(Finding ...$actList): BuildRun
    {
        return new BuildRun('acme', 42, 'a rework', new Rework(array_values($actList), null, ''), startHead: self::HEAD);
    }

    private function finding(string $id, string $text): Finding
    {
        return new Finding($id, Severity::P1, 'src/A.php', 3, null, $text, FixableBy::Developer, false, null, null);
    }

    private function stopped(string $said): BuildJobOutcome
    {
        return new BuildJobOutcome(BuildVerdict::NoCommits)->limitedBy(new AccountLimit(null, $said));
    }
}
