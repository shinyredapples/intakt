<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use DoctrineMigrations\Version20261114120000;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootHarness;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\BootState;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Watcher\Contract\FailingMain;
use Intakt\Core\Watcher\Contract\FailingMains;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\BootRecord;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootResults;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\Log\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[Group('persistence')]
#[CoversClass(BootResults::class)]
#[CoversClass(BootRecord::class)]
#[CoversClass(Version20261114120000::class)]
#[UsesClass(BootKey::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(BootHarness::class)]
#[UsesClass(BootOutcome::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(HeldCredentialRedactor::class)]
#[UsesClass(FailingMains::class)]
#[UsesClass(FailingMain::class)]
#[UsesClass(FailedBoot::class)]
#[UsesClass(PayloadFields::class)]
final class BootResultsTest extends KernelTestCase
{
    private const string IMAGE = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';
    private const string REFUSED = 'composer install failed: The "https://codeload.github.com/acme/widgets/legacy.zip/1" file could not be downloaded (HTTP/2 429)';

    private const string EMPTY_LOG_TIMEOUT = 'no answer within 30 seconds: the server log is empty';

    private EntityManagerInterface $entities;
    private MockClock $clock;
    private DashboardLedger $ledger;
    private LockFactory $locks;

    public function testMainsBootResultIsReusedForTheSameCommitAndToolFingerprint(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);

        $results->ofMain($this->at('a'), 'tools-1');
        $second = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertCount(1, $bus->booted);
        self::assertSame(BootState::Booted, $second->state);
    }

    public function testMainsBootResultIsReusedAfterTheEntityManagerForgotIt(): void
    {
        $bus = new BootingBus(BootOutcome::failed('The server did not start.'));
        $this->results($bus)->ofMain($this->at('a'), 'tools-1');
        $this->entities->clear();

        $again = $this->results($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertCount(1, $bus->booted);
        self::assertSame(BootState::Failed, $again->state);
        self::assertSame('The server did not start.', $again->reason);
    }

    public function testMainsBootResultIsRecomputedWhenMainsCommitChanges(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('b'), 'tools-1');

        self::assertCount(2, $bus->booted);
        self::assertSame(str_repeat('b', 40), $bus->booted[1]->at->commit->hash);
    }

    public function testMainsBootResultIsRecomputedWhenTheToolFingerprintChanges(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-2');

        self::assertCount(2, $bus->booted);
    }

    public function testMainsBootResultOfAnotherProjectIsNotReused(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain(new BootAt('beta', $this->source(), new CommitId(str_repeat('a', 40)), self::IMAGE), 'tools-1');

        self::assertCount(2, $bus->booted);
    }

    public function testACrashedMainBootInsideTheBackOffIsAnsweredWithoutBootingAgain(): void
    {
        $bus = new BootingBus(BootOutcome::crashed('composer could not run'));
        $results = $this->results($bus);
        $first = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        $this->clock->modify('+4 minutes 59 seconds');
        $second = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Crashed, $first->state);
        self::assertSame('composer could not run', $second->reason);
        self::assertCount(1, $bus->booted);
    }

    public function testACrashedMainBootIsBootedAgainOnceTheBackOffHasPassed(): void
    {
        $bus = new BootingBus(BootOutcome::crashed('composer could not run'));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+5 minutes');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(2, $bus->booted);
    }

    public function testACrashAfterAnExpiredCrashStartsANewBackOff(): void
    {
        $bus = new BootingBus(BootOutcome::crashed('composer could not run'));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $results->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+4 minutes');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(2, $bus->booted);
    }

    public function testAFreshCrashThatAnotherWorkerStoredOverAnExpiredOneIsAnsweredWithoutBootingAgain(): void
    {
        $bus = new BootingBus(BootOutcome::crashed('composer could not run'));
        $results = $this->results($bus);
        $otherWorker = new BootResults($bus, new EntityManager($this->entities->getConnection(), $this->entities->getConfiguration()), $this->clock, new WatcherLedger($this->ledger), $this->redactor(), $this->logger(), self::createStub(ManagerRegistry::class), $this->locks);
        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $otherWorker->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+1 second');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(2, $bus->booted);
    }

    public function testABootedResultThatReplacesAnExpiredCrashIsKeptForGood(): void
    {
        $bus = new BootingBus(BootOutcome::crashed('composer could not run'));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $bus->outcome = BootOutcome::booted();
        $results->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+1 day');
        $later = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Booted, $later->state);
        self::assertCount(2, $bus->booted);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function definiteFailures(): iterable
    {
        yield 'a lock file that does not match' => ['composer install failed: Required package "foo/bar" is not present in the lock file.'];
        yield 'a server that exits' => ['the server exited: the server log is empty'];
        yield 'a timeout with log output' => ['no answer within 30 seconds: PHP Fatal error: the cache cannot be warmed up.'];
        yield 'a failure whose text quotes a timeout with an empty log' => ['HTTP 500: '.self::EMPTY_LOG_TIMEOUT];
        yield 'a failure whose text quotes a refused download' => [self::REFUSED];
    }

    #[DataProvider('definiteFailures')]
    public function testADefiniteFailureIsKeptLongAfterTheBackOffWindowWithItsAlert(string $reason): void
    {
        $bus = new BootingBus(BootOutcome::failed($reason));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+1 day');
        $later = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Failed, $later->state);
        self::assertCount(1, $bus->booted);
        self::assertSame([$reason], $this->bannerReasons());
    }

    public function testMainIsNotBootedAgainInsideTheBackOffOfARefusedDownload(): void
    {
        $bus = new BootingBus(BootOutcome::failedDownload(self::REFUSED));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $this->entities->clear();

        $this->clock->modify('+4 minutes 59 seconds');
        $second = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertEquals(BootOutcome::failedDownload(self::REFUSED), $second);
        self::assertCount(1, $bus->booted);
    }

    public function testAMainWhoseDownloadWasRefusedIsBootedAgainAfterTheBackOffAndThenKeptForGood(): void
    {
        $bus = new BootingBus(BootOutcome::failedDownload(self::REFUSED));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $bus->outcome = BootOutcome::booted();
        $results->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+1 day');
        $this->entities->clear();
        $later = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Booted, $later->state);
        self::assertCount(2, $bus->booted);
    }

    public function testADefiniteFailureAfterARefusedDownloadIsKeptAndRecordsOneAlert(): void
    {
        $bus = new BootingBus(BootOutcome::failedDownload(self::REFUSED));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $bus->outcome = BootOutcome::failed('No status.');
        $results->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+1 day');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(2, $bus->booted);
        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
        self::assertSame(['No status.'], $this->bannerReasons());
    }

    // The board shows a booted main before, because only then would a stored failure add a line for it.
    public function testARefusedDownloadOfMainRaisesNoAlertAndIsMarkedInItsOneLedgerLine(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);
        $results->ofMain($this->at('b'), 'tools-1');
        $bus->outcome = BootOutcome::failedDownload(self::REFUSED);

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');

        $lines = iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed));
        self::assertSame([], $this->bannerReasons());
        self::assertCount(0, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
        self::assertCount(2, $lines);
        self::assertSame(
            ['project' => 'alpha', 'main' => str_repeat('a', 40), 'tool_fingerprint' => 'tools-1', 'state' => 'failed', 'reason' => self::REFUSED, 'download_refused' => true],
            json_decode($lines[1]->event->payload, true),
        );
    }

    public function testAFreshRefusalThatAnotherWorkerStoredOverAnExpiredOneIsAnsweredWithoutBootingAgain(): void
    {
        $bus = new BootingBus(BootOutcome::failedDownload(self::REFUSED));
        $results = $this->results($bus);
        $otherWorker = new BootResults($bus, new EntityManager($this->entities->getConnection(), $this->entities->getConfiguration()), $this->clock, new WatcherLedger($this->ledger), $this->redactor(), $this->logger(), self::createStub(ManagerRegistry::class), $this->locks);
        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $otherWorker->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+1 second');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(2, $bus->booted);
    }

    // Forced order, because only a pass stored while this worker's download is refused again could be replaced by it.
    public function testARefusedDownloadDoesNotReplaceThePassAnotherWorkerStoredMeanwhile(): void
    {
        $bus = new BootingBus(BootOutcome::failedDownload(self::REFUSED));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $otherWorker = new BootResults(new BootingBus(BootOutcome::booted()), new EntityManager($this->entities->getConnection(), $this->entities->getConfiguration()), $this->clock, new WatcherLedger($this->ledger), $this->redactor(), $this->logger(), self::createStub(ManagerRegistry::class), $this->locks);
        $bus->meanwhile = fn (): BootRecord => $otherWorker->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');
        $bus->meanwhile = null;

        self::assertSame(BootState::Booted, $results->ofMain($this->at('a'), 'tools-1')->outcome()->state);
        self::assertCount(2, $bus->booted);
    }

    // The board shows a booted main before, because only then would a stored failure add a line for it.
    public function testMainsFirstEmptyLogTimeoutIsAnsweredInsideTheBackOffWithoutABootAnAlertOrABanner(): void
    {
        $this->results(new BootingBus(BootOutcome::booted()))->ofMain($this->at('b'), 'tools-1');
        $bus = new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT));
        $this->results($bus)->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+4 minutes 59 seconds');
        $second = $this->otherWorker($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        $lines = iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed));
        self::assertEquals(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT), $second);
        self::assertCount(1, $bus->booted);
        self::assertSame([[], 0], [$this->bannerReasons(), $this->alerts()]);
        self::assertCount(2, $lines);
        self::assertSame(
            ['project' => 'alpha', 'main' => str_repeat('a', 40), 'tool_fingerprint' => 'tools-1', 'state' => 'failed', 'reason' => self::EMPTY_LOG_TIMEOUT, 'first_timeout' => true],
            json_decode($lines[1]->event->payload, true),
        );
    }

    public function testAMainThatTimedOutOnceWithAnEmptyLogIsBootedAgainAfterTheBackOffAndItsPassIsKeptForGood(): void
    {
        $bus = new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT));
        $this->results($bus)->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $bus->outcome = BootOutcome::booted();
        $this->results($bus)->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+1 day');
        $later = $this->otherWorker($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Booted, $later->state);
        self::assertCount(2, $bus->booted);
        self::assertSame([[], 0], [$this->bannerReasons(), $this->alerts()]);
    }

    // Each ask by a worker of its own, because a restart must not forget that main's one retry is used.
    public function testASecondEmptyLogTimeoutOfMainIsKeptForGoodWithOneAlertAcrossRestarts(): void
    {
        $bus = new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT));
        $this->otherWorker($bus)->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $this->otherWorker($bus)->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+1 day');
        $later = $this->otherWorker($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Failed, $later->state);
        self::assertCount(2, $bus->booted);
        self::assertSame([[self::EMPTY_LOG_TIMEOUT], 1], [$this->bannerReasons(), $this->alerts()]);
    }

    public function testAnotherMainCommitOrToolFingerprintGetsARetryOfItsOwn(): void
    {
        $bus = new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');

        $results->ofMain($this->at('b'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-2');

        self::assertSame(0, $this->alerts());
    }

    /**
     * @return iterable<string, array{BootOutcome}>
     */
    public static function temporaryResults(): iterable
    {
        yield 'a crash' => [BootOutcome::crashed('composer could not run')];
        yield 'a refused download' => [BootOutcome::failedDownload(self::REFUSED)];
    }

    #[DataProvider('temporaryResults')]
    public function testATemporaryResultBetweenTwoEmptyLogTimeoutsGrantsMainNoSecondRetry(BootOutcome $between): void
    {
        $bus = new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT));
        $this->otherWorker($bus)->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $bus->outcome = $between;
        $this->otherWorker($bus)->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $bus->outcome = BootOutcome::failed(self::EMPTY_LOG_TIMEOUT);
        $this->otherWorker($bus)->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+1 day');
        $this->otherWorker($bus)->ofMain($this->at('a'), 'tools-1');

        self::assertCount(3, $bus->booted);
        self::assertSame(1, $this->alerts());
    }

    // Forced order: the other worker stores first and its back-off ends while this one still boots, because a late store over it would start a new back-off and hand main another first timeout.
    public function testTwoWorkersThatStoreMainsFirstEmptyLogTimeoutCountItOnce(): void
    {
        $bus = new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT));
        $winner = $this->otherWorker($bus);
        $slow = new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT));
        $slow->meanwhile = function () use ($winner): void {
            $winner->ofMain($this->at('a'), 'tools-1');
            $this->clock->modify('+5 minutes');
        };
        $this->results($slow)->ofMain($this->at('a'), 'tools-1');
        self::assertSame([0, []], [$this->alerts(), $this->bannerReasons()]);

        $winner->ofMain($this->at('a'), 'tools-1');
        self::assertSame([2, 1, 1], [count($bus->booted), count($slow->booted), $this->alerts()], 'The next ask is the one retry.');

        $this->clock->modify('+1 day');
        $winner->ofMain($this->at('a'), 'tools-1');
        self::assertSame([2, 1], [count($bus->booted), $this->alerts()], 'The second timeout is kept for good.');
    }

    #[DataProvider('temporaryResults')]
    public function testATemporaryResultOfAWorkerThatMissedTheFirstTimeoutDoesNotForgetIt(BootOutcome $late): void
    {
        $bus = new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT));
        $winner = $this->otherWorker($bus);
        $slow = new BootingBus($late);
        $slow->meanwhile = fn (): BootRecord => $winner->ofMain($this->at('a'), 'tools-1');
        $this->results($slow)->ofMain($this->at('a'), 'tools-1');

        $this->clock->modify('+5 minutes');
        $winner->ofMain($this->at('a'), 'tools-1');

        self::assertCount(2, $bus->booted);
        self::assertSame(1, $this->alerts());
    }

    public function testAPassReplacesTheFirstTimeoutAnotherWorkerStoredMeanwhile(): void
    {
        $timedOut = $this->otherWorker(new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT)));
        $bus = new BootingBus(BootOutcome::booted());
        $bus->meanwhile = fn (): BootRecord => $timedOut->ofMain($this->at('a'), 'tools-1');
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertSame(BootState::Booted, $results->ofMain($this->at('a'), 'tools-1')->outcome()->state);
        self::assertCount(1, $bus->booted);
    }

    public function testASecondTimeoutDoesNotReplaceThePassAnotherWorkerStoredMeanwhile(): void
    {
        $bus = new BootingBus(BootOutcome::failed(self::EMPTY_LOG_TIMEOUT));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $passed = $this->otherWorker(new BootingBus(BootOutcome::booted()));
        $bus->meanwhile = fn (): BootRecord => $passed->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');
        $bus->meanwhile = null;

        self::assertSame(BootState::Booted, $results->ofMain($this->at('a'), 'tools-1')->outcome()->state);
        self::assertCount(2, $bus->booted);
        self::assertSame([0, []], [$this->alerts(), $this->bannerReasons()]);
    }

    public function testACrashInsideTheBackOffAppendsNoSecondLedgerEventAndOneAfterItAppendsOne(): void
    {
        $results = $this->results(new BootingBus(BootOutcome::crashed('composer could not run')));
        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');
        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed)));

        $this->clock->modify('+5 minutes');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(2, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed)));
    }

    public function testABootThatThrowsNeverReachesTheCallerAndIsACrashedOutcome(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $bus->throws = true;

        $outcome = $this->results($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Crashed, $outcome->state);
        self::assertSame('RuntimeException: The query bus is down.', $outcome->reason);
    }

    public function testComputingABootResultAppendsOneBootResultEventAndACacheHitAppendsNone(): void
    {
        $results = $this->results(new BootingBus(BootOutcome::failed('No status.')));

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');

        $events = iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed));
        self::assertCount(1, $events);
        self::assertSame(
            ['project' => 'alpha', 'main' => str_repeat('a', 40), 'tool_fingerprint' => 'tools-1', 'state' => 'failed', 'reason' => 'No status.'],
            json_decode($events[0]->event->payload, true),
        );
    }

    public function testTheRecordHoldsTheMomentItWasComputed(): void
    {
        $this->results(new BootingBus(BootOutcome::booted()))->ofMain($this->at('a'), 'tools-1');
        $this->entities->clear();

        $record = $this->entities->find(BootRecord::class, ['project' => 'alpha', 'main' => str_repeat('a', 40), 'toolFingerprint' => 'tools-1']);

        self::assertInstanceOf(BootRecord::class, $record);
        self::assertSame('2026-11-13T10:00:00+00:00', $record->recordedAt()->format(DATE_ATOM));
        self::assertTrue($this->key('a', 'tools-1')->equals($record->key()));
    }

    public function testACacheMissThatAnotherWorkerStoredMeanwhileStillReturnsItsOutcome(): void
    {
        $other = new EntityManager($this->entities->getConnection(), $this->entities->getConfiguration());
        $otherWorker = new BootResults(new BootingBus(BootOutcome::booted()), $other, $this->clock, new WatcherLedger($this->ledger), $this->redactor(), $this->logger(), self::createStub(ManagerRegistry::class), $this->locks);
        $bus = new BootingBus(BootOutcome::booted());
        $bus->meanwhile = fn (): BootRecord => $otherWorker->ofMain($this->at('a'), 'tools-1');

        $outcome = $this->results($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Booted, $outcome->state);
        self::assertTrue($this->entities->isOpen());
    }

    public function testOfTwoWorkersThatBootTheSameMainOnlyTheOneWhosePassIsStoredRunsTheStepAfterIt(): void
    {
        $ran = [];
        $other = new EntityManager($this->entities->getConnection(), $this->entities->getConfiguration());
        $otherWorker = new BootResults(new BootingBus(BootOutcome::booted()), $other, $this->clock, new WatcherLedger($this->ledger), $this->redactor(), $this->logger(), self::createStub(ManagerRegistry::class), $this->locks);
        $bus = new BootingBus(BootOutcome::booted());
        $bus->meanwhile = function () use ($otherWorker, &$ran): BootRecord {
            return $otherWorker->ofMain($this->at('a'), 'tools-1', static function () use (&$ran): void {
                $ran[] = 'the worker that stored first';
            });
        };

        $this->results($bus)->ofMain($this->at('a'), 'tools-1', static function () use (&$ran): void {
            $ran[] = 'the worker that lost the race';
        });

        self::assertSame(['the worker that stored first'], $ran);
    }

    public function testABootResultThatCannotBeStoredIsStillReturnedAndTheFailureIsLogged(): void
    {
        $bus = new BootingBus(BootOutcome::failed('The server did not start.'));
        $bus->meanwhile = fn (): int|string => $this->entities->getConnection()->executeStatement('DROP TABLE watcher_boot_result');

        $outcome = $this->results($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Failed, $outcome->state);
        self::assertTrue($this->entities->isOpen());
        self::assertLoggedError('error', "Main's boot result could not be stored, so main boots again next time.");
    }

    public function testAStoredResultThatCannotBeReadIsBootedAgainAndTheFailureIsLogged(): void
    {
        $this->entities->getConnection()->executeStatement('DROP TABLE watcher_boot_result');
        $bus = new BootingBus(BootOutcome::booted());

        $outcome = $this->results($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Booted, $outcome->state);
        self::assertCount(1, $bus->booted);
        self::assertLoggedError('error', "Main's stored boot result could not be read, so main boots again.");
        self::assertLoggedError('error', "Main's boot result could not be stored, so main boots again next time.");
    }

    public function testACredentialInTheMessageOfAThrowingBootReachesNeitherTheCallerNorTheLedger(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $bus->meanwhile = static fn (): never => throw new RuntimeException('Authorization: Bearer synthetic-private-token');

        $outcome = $this->results($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertStringStartsWith('RuntimeException: Authorization: ', $outcome->reason);
        self::assertStringNotContainsString('synthetic-private-token', $outcome->reason);
        self::assertStringNotContainsString('synthetic-private-token', $this->recordedPayload());
    }

    public function testACredentialInTheReasonOfAFailedBootIsNotStored(): void
    {
        $this->results(new BootingBus(BootOutcome::failed('clone failed: https://user:synthetic-private-token@localhost/alpha.git')))->ofMain($this->at('a'), 'tools-1');
        $this->entities->clear();

        $stored = $this->results(new BootingBus(BootOutcome::booted()))->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Failed, $stored->state);
        self::assertStringNotContainsString('synthetic-private-token', $stored->reason);
    }

    public function testACrashReasonThatIsNotUtf8IsStillReturnedAndRecordedInTheLedger(): void
    {
        $outcome = $this->results(new BootingBus(BootOutcome::crashed("tool error: \xFF")))->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Crashed, $outcome->state);
        self::assertSame('tool error: ?', $outcome->reason);
        self::assertStringContainsString('tool error: ?', $this->recordedPayload());
    }

    public function testAFailedReasonThatIsNotUtf8IsStoredScrubbed(): void
    {
        $this->results(new BootingBus(BootOutcome::failed("server said \xFF")))->ofMain($this->at('a'), 'tools-1');
        $this->entities->clear();

        $stored = $this->results(new BootingBus(BootOutcome::booted()))->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame('server said ?', $stored->reason);
    }

    public function testALedgerLineThatCannotBeWrittenStillReturnsTheOutcomeAndIsLogged(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturn(AppendResult::failed('The ledger is down.'));
        $results = new BootResults(new BootingBus(BootOutcome::booted()), $this->entities, $this->clock, new WatcherLedger($ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks);

        $outcome = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Booted, $outcome->state);
        self::assertLoggedError('error', "Main's computed boot result could not be recorded in the ledger.");
    }

    public function testAMainThatFailsToBootRecordsOneAlertAndAskingAgainRecordsNoSecondOne(): void
    {
        $results = $this->results(new BootingBus(BootOutcome::failed('No status.')));

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');

        $alerts = iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed));
        self::assertCount(1, $alerts);
        self::assertSame(
            ['project' => 'alpha', 'main' => str_repeat('a', 40), 'tool_fingerprint' => 'tools-1', 'reason' => 'No status.'],
            json_decode($alerts[0]->event->payload, true),
        );
    }

    public function testAMainThatBootsRecordsNoAlert(): void
    {
        $this->results(new BootingBus(BootOutcome::booted()))->ofMain($this->at('a'), 'tools-1');

        self::assertCount(0, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testACrashedMainBootRecordsNoAlert(): void
    {
        $this->results(new BootingBus(BootOutcome::crashed('composer could not run')))->ofMain($this->at('a'), 'tools-1');

        self::assertCount(0, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testAFailedMainThatAnotherWorkerStoredFirstRecordsNoAlertForThisWorker(): void
    {
        $other = new EntityManager($this->entities->getConnection(), $this->entities->getConfiguration());
        $otherLedger = new DashboardLedger();
        $otherWorker = new BootResults(new BootingBus(BootOutcome::failed('No status.')), $other, $this->clock, new WatcherLedger($otherLedger), $this->redactor(), $this->logger(), self::createStub(ManagerRegistry::class), $this->locks);
        $bus = new BootingBus(BootOutcome::failed('No status.'));
        $bus->meanwhile = fn (): BootRecord => $otherWorker->ofMain($this->at('a'), 'tools-1');

        $this->results($bus)->ofMain($this->at('a'), 'tools-1');

        self::assertCount(0, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
        self::assertCount(1, iterator_to_array($otherLedger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testACredentialInTheReasonOfAFailedMainIsNotInTheAlert(): void
    {
        $this->results(new BootingBus(BootOutcome::failed('clone failed: https://user:synthetic-private-token@localhost/alpha.git')))->ofMain($this->at('a'), 'tools-1');

        $alerts = iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed));
        self::assertCount(1, $alerts);
        self::assertStringNotContainsString('synthetic-private-token', $alerts[0]->event->payload);
    }

    public function testAnAlertTheLedgerRefusesStillReturnsTheOutcomeAndIsLogged(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturnCallback(static fn (LedgerEvent $event): AppendResult => LedgerEventKind::MainBootFailed === $event->kind ? AppendResult::failed('The ledger is down.') : AppendResult::appended(Uuid::v7()));
        $results = new BootResults(new BootingBus(BootOutcome::failed('No status.')), $this->entities, $this->clock, new WatcherLedger($ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks);

        $outcome = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Failed, $outcome->state);
        self::assertLoggedError('error', "Main's boot failure could not be recorded in the ledger as an alert.");
    }

    public function testAFailingMainIsFoundFromTheBootLinesOfTheProjectOnly(): void
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('readOfKindsMentioning')->with(new Mentions('"project":"acme"'), LedgerEventKind::BootResultComputed, LedgerEventKind::MainBootFailed)->willReturn(new RecordedEvents([
            new RecordedEvent(new UuidV7(), new LedgerEvent(LedgerEventKind::MainBootFailed, '{"project":"acme","main":"abc","tool_fingerprint":"tools-1","reason":"No status."}'), new DateTimeImmutable('2026-10-27 12:00:00')),
        ]));
        $ledger->expects(self::never())->method('readMentioning');

        self::assertEquals(new FailingMain('acme', 'abc', 'tools-1', 'No status.'), new WatcherLedger($ledger)->failingMainOf('acme'));
    }

    public function testAnAlertTheLedgerRefusedIsRecordedOnceWhenTheLedgerRecovers(): void
    {
        $refusals = 1;
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback($this->ledger->readOfKindsMentioning(...));
        $ledger->method('append')->willReturnCallback(function (LedgerEvent $event) use (&$refusals): AppendResult {
            return LedgerEventKind::MainBootFailed === $event->kind && $refusals-- > 0 ? AppendResult::failed('The ledger is down.') : $this->ledger->append($event);
        });
        $bus = new BootingBus(BootOutcome::failed('No status.'));
        $results = new BootResults($bus, $this->entities, $this->clock, new WatcherLedger($ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks);
        $results->ofMain($this->at('a'), 'tools-1');

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(1, $bus->booted);
        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
        self::assertLoggedError('error', "Main's boot failure could not be recorded in the ledger as an alert.");
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAnAlertWhoseWorkerIsKilledBeforeItIsAppendedIsRecordedOnceByARestartedWorker(): void
    {
        $ended = $this->signalThatEndedAWorkerKilledAtTheAlert();
        $bus = new BootingBus(BootOutcome::failed('No status.'));
        $restarted = $this->results($bus);

        $restarted->ofMain($this->at('a'), 'tools-1');
        $restarted->ofMain($this->at('a'), 'tools-1');

        self::assertSame(SIGKILL, $ended, 'The worker reached the append of the alert and was killed there.');
        self::assertCount(0, $bus->booted, 'The killed worker stored the failed result, so the restarted one reads it.');
        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testAnAlertTheLedgerStoredInATransactionThatFailsIsRolledBackAndRecordedOnceByALaterAsk(): void
    {
        $stored = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $stored);
        $failures = 1;
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback($stored->readOfKindsMentioning(...));
        $ledger->method('append')->willReturnCallback(static function (LedgerEvent $event) use ($stored, &$failures): AppendResult {
            $appended = $stored->append($event);

            return LedgerEventKind::MainBootFailed === $event->kind && $failures-- > 0 ? AppendResult::failed('The answer was lost.') : $appended;
        });
        $results = new BootResults(new BootingBus(BootOutcome::failed('No status.')), $this->entities, $this->clock, new WatcherLedger($ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks);
        $results->ofMain($this->at('a'), 'tools-1');

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(1, iterator_to_array($stored->readOfKind(LedgerEventKind::MainBootFailed)));
        self::assertLoggedError('error', "Main's boot failure could not be recorded in the ledger as an alert.");
    }

    public function testAFailureThatReplacesAnExpiredCrashRecordsOneAlert(): void
    {
        $bus = new BootingBus(BootOutcome::crashed('composer could not run'));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $this->clock->modify('+5 minutes');
        $bus->outcome = BootOutcome::failed('No status.');

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(2, $bus->booted);
        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testARolledBackAlertLeavesAManagerThatRecordsTheRetryOnceAndNoAlertForALaterCrash(): void
    {
        $stored = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $stored);
        $failures = 1;
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback($stored->readOfKindsMentioning(...));
        $ledger->method('append')->willReturnCallback(static function (LedgerEvent $event) use ($stored, &$failures): AppendResult {
            $appended = $stored->append($event);

            return LedgerEventKind::MainBootFailed === $event->kind && $failures-- > 0 ? AppendResult::failed('The answer was lost.') : $appended;
        });
        $bus = new BootingBus(BootOutcome::failed('No status.'));
        $results = new BootResults($bus, $this->entities, $this->clock, new WatcherLedger($ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks);
        $results->ofMain($this->at('a'), 'tools-1');

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');
        new BootResults(new BootingBus(BootOutcome::crashed('composer could not run')), $this->entities, $this->clock, new WatcherLedger($ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks)->ofMain($this->at('b'), 'tools-1');

        self::assertCount(1, $bus->booted);
        self::assertCount(1, iterator_to_array($stored->readOfKind(LedgerEventKind::MainBootFailed)));
        self::assertTrue($this->entities->isOpen());
        self::assertLoggedError('error', "Main's boot failure could not be recorded in the ledger as an alert.");
    }

    public function testAPendingAlertThatCannotBeClaimedStillReturnsTheOutcomeAndIsLogged(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturn(AppendResult::failed('The ledger is down.'));
        $results = new BootResults(new BootingBus(BootOutcome::failed('No status.')), $this->entities, $this->clock, new WatcherLedger($ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks);
        $results->ofMain($this->at('a'), 'tools-1');
        // Read into the entity manager first, because only a row it already holds answers the ask after the table is gone.
        $this->entities->find(BootRecord::class, ['project' => 'alpha', 'main' => str_repeat('a', 40), 'toolFingerprint' => 'tools-1']);
        $this->entities->getConnection()->executeStatement('DROP TABLE watcher_boot_result');

        $outcome = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Failed, $outcome->state);
        self::assertTrue($this->entities->isOpen());
        self::assertLoggedError('error', "Main's computed boot result could not be recorded in the ledger.");
        self::assertLoggedErrors(2, "Main's boot failure could not be recorded in the ledger as an alert.");
        self::assertLoggedError('error', "Main's stored boot result could not be recorded in the ledger.");
    }

    public function testAFailedMainStoredBeforeTheAlertExistedGetsItsAlertOnceAfterTheMigration(): void
    {
        $this->storedBeforeTheAlertExisted(BootOutcome::failed('No status.'));
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(0, $bus->booted);
        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testABootedMainStoredBeforeTheAlertExistedGetsNoAlertAfterTheMigration(): void
    {
        $this->storedBeforeTheAlertExisted(BootOutcome::booted());
        $bus = new BootingBus(BootOutcome::failed('No status.'));

        $outcome = $this->results($bus)->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Booted, $outcome->state);
        self::assertCount(0, $bus->booted);
        self::assertCount(0, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testAnAlertAnotherWorkerAlreadyRecordedIsNotRecordedAgainByACacheHit(): void
    {
        $this->results(new BootingBus(BootOutcome::failed('No status.')))->ofMain($this->at('a'), 'tools-1');
        $other = new EntityManager($this->entities->getConnection(), $this->entities->getConfiguration());

        new BootResults(new BootingBus(BootOutcome::booted()), $other, $this->clock, new WatcherLedger($this->ledger), $this->redactor(), $this->logger(), self::createStub(ManagerRegistry::class), $this->locks)->ofMain($this->at('a'), 'tools-1');

        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testABootedResultThatLostTheStoreToAFailedMainKeepsTheBannerOfTheFailure(): void
    {
        $other = new EntityManager($this->entities->getConnection(), $this->entities->getConfiguration());
        $winner = new BootResults(new BootingBus(BootOutcome::failed('No status.')), $other, $this->clock, new WatcherLedger($this->ledger), $this->redactor(), $this->logger(), self::createStub(ManagerRegistry::class), $this->locks);
        $bus = new BootingBus(BootOutcome::booted());
        $bus->meanwhile = fn (): BootRecord => $winner->ofMain($this->at('a'), 'tools-1');

        $this->results($bus)->ofMain($this->at('a'), 'tools-1');

        self::assertSame(BootState::Failed, $winner->ofMain($this->at('a'), 'tools-1')->outcome()->state);
        self::assertSame(['alpha'], array_map(static fn (FailingMain $main): string => $main->project, new FailingMains()->in($this->ledger->readInOrder())));
    }

    public function testGoingBackToAFailedMainWhoseResultIsStoredShowsTheBannerAgainWithOneAlert(): void
    {
        $bus = new BootingBus(BootOutcome::failed('A fails.'));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $bus->outcome = BootOutcome::booted();
        $results->ofMain($this->at('b'), 'tools-1');
        self::assertSame([], $this->bannerReasons());

        $outcome = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Failed, $outcome->state);
        self::assertSame(['A fails.'], $this->bannerReasons());
        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testGoingBackToABootedMainWhoseResultIsStoredClearsTheBannerWithOneAlert(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);
        $results->ofMain($this->at('b'), 'tools-1');
        $bus->outcome = BootOutcome::failed('A fails.');
        $results->ofMain($this->at('a'), 'tools-1');
        self::assertSame(['A fails.'], $this->bannerReasons());

        $outcome = $results->ofMain($this->at('b'), 'tools-1')->outcome();

        self::assertSame(BootState::Booted, $outcome->state);
        self::assertSame([], $this->bannerReasons());
        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testGoingBackToAToolFingerprintWhoseFailureIsStoredShowsTheBannerAgain(): void
    {
        $bus = new BootingBus(BootOutcome::failed('A fails.'));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $bus->outcome = BootOutcome::booted();
        $results->ofMain($this->at('a'), 'tools-2');

        $results->ofMain($this->at('a'), 'tools-1');

        self::assertSame(['A fails.'], $this->bannerReasons());
    }

    public function testRepeatedCacheHitsOfTheSameStateAppendOnlyTheLineOfTheChange(): void
    {
        $bus = new BootingBus(BootOutcome::failed('A fails.'));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $bus->outcome = BootOutcome::booted();
        $results->ofMain($this->at('b'), 'tools-1');

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');

        $lines = array_map(static fn (RecordedEvent $recorded): mixed => json_decode($recorded->event->payload, true), iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed)));
        self::assertCount(3, $lines);
        self::assertSame(
            ['project' => 'alpha', 'main' => str_repeat('a', 40), 'tool_fingerprint' => 'tools-1', 'state' => 'failed', 'reason' => 'A fails.', 'read_from' => 'store'],
            $lines[2],
        );
    }

    public function testACacheHitOfTheStateTheLedgerAlreadyShowsAppendsNoLine(): void
    {
        $results = $this->results(new BootingBus(BootOutcome::booted()));
        $results->ofMain($this->at('a'), 'tools-1');

        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed)));
    }

    public function testACacheHitOfAnotherProjectsStateStillAppendsTheLineOfThisProject(): void
    {
        $results = $this->results(new BootingBus(BootOutcome::failed('A fails.')));
        $results->ofMain($this->at('a'), 'tools-1');
        $this->ledger->bootMain('alpha', str_repeat('b', 40));
        $this->ledger->computeFailedMain('alphabet', str_repeat('c', 40), 'Alphabet fails.');

        $results->ofMain($this->at('a'), 'tools-1');

        self::assertSame(['A fails.'], $this->bannerReasons());
    }

    public function testAStoredCrashInsideItsBackOffAppendsNoLineAfterABootedMain(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);
        $results->ofMain($this->at('b'), 'tools-1');
        $bus->outcome = BootOutcome::crashed('composer could not run');
        $results->ofMain($this->at('a'), 'tools-1');

        $results->ofMain($this->at('a'), 'tools-1');

        self::assertCount(2, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed)));
    }

    public function testAStoredResultTheLedgerRefusesToRecordIsStillAnsweredAndIsLogged(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturnCallback($this->ledger->readOfKindsMentioning(...));
        $ledger->method('append')->willReturnCallback(fn (LedgerEvent $event): AppendResult => str_contains($event->payload, '"read_from"') ? AppendResult::failed('The ledger is down.') : $this->ledger->append($event));
        $bus = new BootingBus(BootOutcome::failed('A fails.'));
        $results = new BootResults($bus, $this->entities, $this->clock, new WatcherLedger($ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks);
        $results->ofMain($this->at('a'), 'tools-1');
        $bus->outcome = BootOutcome::booted();
        $results->ofMain($this->at('b'), 'tools-1');

        $outcome = $results->ofMain($this->at('a'), 'tools-1')->outcome();

        self::assertSame(BootState::Failed, $outcome->state);
        self::assertCount(2, $bus->booted);
        self::assertLoggedError('error', "Main's stored boot result could not be recorded in the ledger.");
    }

    public function testGoingBackToABootedMainClearsTheBannerAfterALateComputedBootedLineTheBoardPassedOver(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);
        $results->ofMain($this->at('b'), 'tools-1');
        $bus->outcome = BootOutcome::failed('A fails.');
        $results->ofMain($this->at('a'), 'tools-1');
        new WatcherLedger($this->ledger)->bootResultComputed($this->key('b', 'tools-1'), BootOutcome::booted());
        self::assertSame(['A fails.'], $this->bannerReasons());

        $results->ofMain($this->at('b'), 'tools-1');

        self::assertSame([], $this->bannerReasons());
    }

    public function testGoingBackToAFailedMainShowsItsOwnReasonWhileTheBannerShowsAnotherFailedMain(): void
    {
        $bus = new BootingBus(BootOutcome::failed('A fails.'));
        $results = $this->results($bus);
        $results->ofMain($this->at('a'), 'tools-1');
        $bus->outcome = BootOutcome::failed('C fails.');
        $results->ofMain($this->at('c'), 'tools-1');

        $results->ofMain($this->at('a'), 'tools-1');
        $results->ofMain($this->at('a'), 'tools-1');

        self::assertSame(['A fails.'], $this->bannerReasons());
        self::assertCount(3, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed)));
        self::assertCount(2, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    public function testTwoCacheHitsThatReadTheBoardAtOnceRecordTheChangeOnce(): void
    {
        $bus = new BootingBus(BootOutcome::booted());
        $results = $this->results($bus);
        $results->ofMain($this->at('b'), 'tools-1');
        $bus->outcome = BootOutcome::failed('A fails.');
        $results->ofMain($this->at('a'), 'tools-1');
        $ledger = self::createStub(Ledger::class);
        $ledger->method('append')->willReturnCallback($this->ledger->append(...));
        $ledger->method('readOfKindsMentioning')->willReturnCallback(function (Mentions $texts, LedgerEventKind ...$kinds) use ($results): RecordedEvents {
            $before = $this->ledger->readOfKindsMentioning($texts, ...$kinds);
            // Run here, because only a hit between this worker's read of the board and its append forces the order of the race.
            $results->ofMain($this->at('b'), 'tools-1');

            return $before;
        });
        $worker = new BootResults($bus, $this->entities, $this->clock, new WatcherLedger($ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks);

        $worker->ofMain($this->at('b'), 'tools-1');

        self::assertCount(1, array_filter(iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed)), static fn (RecordedEvent $recorded): bool => str_contains($recorded->event->payload, '"read_from"')));
        self::assertSame([], $this->bannerReasons());
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->entities = $entities;
        $this->clock = new MockClock('2026-11-13T10:00:00+00:00');
        $this->ledger = new DashboardLedger();
        $this->locks = new LockFactory(new InMemoryStore());
    }

    // On an entity manager of its own, because a restarted worker and a second one know only what the database holds.
    private function otherWorker(BootingBus $bus): BootResults
    {
        return new BootResults($bus, new EntityManager($this->entities->getConnection(), $this->entities->getConfiguration()), $this->clock, new WatcherLedger($this->ledger), $this->redactor(), $this->logger(), self::createStub(ManagerRegistry::class), $this->locks);
    }

    private function alerts(): int
    {
        return count(iterator_to_array($this->ledger->readOfKind(LedgerEventKind::MainBootFailed)));
    }

    /**
     * @return list<string>
     */
    private function bannerReasons(): array
    {
        return array_map(static fn (FailingMain $main): string => $main->reason, new FailingMains()->in($this->ledger->readInOrder()));
    }

    // A forked process on a connection of its own, because only a process that dies runs no further line of the worker and loses its open transaction as a killed worker does.
    private function signalThatEndedAWorkerKilledAtTheAlert(): int
    {
        $dying = self::createStub(Ledger::class);
        $dying->method('append')->willReturnCallback(static function (LedgerEvent $event): AppendResult {
            if (LedgerEventKind::MainBootFailed === $event->kind) {
                posix_kill(posix_getpid(), SIGKILL);
            }

            return AppendResult::appended(Uuid::v7());
        });
        $redactor = $this->redactor();
        $worker = pcntl_fork();
        self::assertNotSame(-1, $worker);

        if (0 === $worker) {
            try {
                $own = new EntityManager(DriverManager::getConnection($this->entities->getConnection()->getParams()), $this->entities->getConfiguration());
                new BootResults(new BootingBus(BootOutcome::failed('No status.')), $own, $this->clock, new WatcherLedger($dying), $redactor, new NullLogger(), self::createStub(ManagerRegistry::class), $this->locks)->ofMain($this->at('a'), 'tools-1');
            } finally {
                // Ended by another signal, because a worker that missed the append must neither pass as killed there nor run the rest of the tests.
                posix_kill(posix_getpid(), SIGTERM);
            }
        }

        $status = 0;
        pcntl_waitpid($worker, $status);
        self::assertIsInt($status);

        return pcntl_wifsignaled($status) ? (int) pcntl_wtermsig($status) : 0;
    }

    // The test schema comes from the mapping, so the column is dropped and the row stored as it was before the migration, which then runs.
    private function storedBeforeTheAlertExisted(BootOutcome $outcome): void
    {
        $connection = $this->entities->getConnection();
        $connection->executeStatement('ALTER TABLE watcher_boot_result DROP COLUMN alert_pending');
        $row = new BootRecord($this->key('a', 'tools-1'), $outcome, $this->clock->now())->row();
        unset($row['alert_pending']);
        $connection->insert(BootRecord::TABLE, $row, BootRecord::rowTypes());
        $migration = new Version20261114120000($connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), array_values($query->getParameters()), array_values(array_filter($query->getTypes(), is_string(...))));
        }
    }

    private function recordedPayload(): string
    {
        $events = iterator_to_array($this->ledger->readOfKind(LedgerEventKind::BootResultComputed));
        self::assertCount(1, $events);

        return $events[0]->event->payload;
    }

    private function results(BootingBus $bus): BootResults
    {
        return new BootResults($bus, $this->entities, $this->clock, new WatcherLedger($this->ledger), $this->redactor(), $this->logger(), $this->registry(), $this->locks);
    }

    private function registry(): ManagerRegistry
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        return $registry;
    }

    private function redactor(): Redactor
    {
        $redactor = self::getContainer()->get(Redactor::class);
        self::assertInstanceOf(Redactor::class, $redactor);

        return $redactor;
    }

    private function logger(): RecordingLogger
    {
        return new RecordingLogger(LogRecords::ofThisRun() ?? self::fail('No log records.'));
    }

    private function key(string $commit, string $fingerprint): BootKey
    {
        return new BootKey('alpha', new CommitId(str_repeat($commit, 40)), $fingerprint);
    }

    private function at(string $commit): BootAt
    {
        return new BootAt('alpha', $this->source(), new CommitId(str_repeat($commit, 40)), self::IMAGE);
    }

    private function source(): ChangeSource
    {
        return new ChangeSource('/repos/alpha', 'main');
    }
}
