<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobImages;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\BootHarness;
use Intakt\Core\Review\Contract\BootHarnessAtMain;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\MainCommit;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\BootRecord;
use Intakt\Core\Watcher\Domain\BootRetry;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootGate;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootResults;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\BootRetries;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\HeadGate;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\MainCanaryClaims;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ProbeCanaries;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProject;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Core\Watcher\RecordedTitle;
use Intakt\Tests\Core\Watcher\TrustedAuthors;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\Log\AssertsLoggedErrors;
use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\Log\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

#[Group('persistence')]
#[CoversClass(BootGate::class)]
#[CoversClass(BootResults::class)]
#[CoversClass(BootRetries::class)]
#[CoversClass(ProbeCanaries::class)]
#[CoversClass(MainCanaryClaims::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeCanary::class)]
#[UsesClass(ProbeFile::class)]
#[UsesClass(ProbeOutcome::class)]
#[UsesClass(RunProbe::class)]
#[UsesClass(HeadDecision::class)]
#[UsesClass(FailedBoot::class)]
#[UsesClass(StartedRound::class)]
#[UsesClass(BootRecord::class)]
#[UsesClass(BootRetry::class)]
#[UsesClass(BootKey::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(DockerEngineFailed::class)]
#[UsesClass(BootHarness::class)]
#[UsesClass(BootHarnessAtMain::class)]
#[UsesClass(BootOutcome::class)]
#[UsesClass(MainCommit::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(OpenChange::class)]
#[UsesClass(WatchedProject::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(HeldCredentialRedactor::class)]
final class BootGateTest extends KernelTestCase
{
    use AssertsLoggedErrors;

    private const string IMAGE_ID = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';
    private const string REBUILT_IMAGE_ID = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';
    private const string EMPTY_LOG_TIMEOUT = 'no answer within 30 seconds: the server log is empty';
    private const string REFUSED = 'composer install failed: The "https://codeload.github.com/acme/widgets/legacy.zip/1" file could not be downloaded (HTTP/2 429)';
    private const string BOOT_IMAGE_ID = 'sha256:3333333333333333333333333333333333333333333333333333333333333333';

    private EntityManagerInterface $entities;
    /** @var list<object> */
    private array $asked = [];
    private BootOutcome $main;
    private BootOutcome $head;
    private ?Throwable $headFails = null;
    private CommitId|string $mainCommit;
    private bool $busDown = false;
    private int $headBoots = 0;
    /** @var array<string, string> */
    private array $images = ['alpha' => 'intakt-job/alpha:review'];
    /** @var array<string, string> */
    private array $imageIds = ['intakt-job/alpha:review' => self::IMAGE_ID, 'intakt-job/alpha:review-2' => self::REBUILT_IMAGE_ID, 'intakt-boot' => self::BOOT_IMAGE_ID];
    private bool $authorTrusted = true;
    private bool $trustCheckDown = false;
    private Ledger $ledger;
    private ProbeOutcome $mainCanary;
    private ProbeOutcome $headCanary;
    private bool $canaryThrows = false;
    private MockClock $clock;
    // Run once while main's canary runs, as another worker would in that window.
    private ?Closure $duringMainCanary = null;

    public function testAHeadThatFailsToBootWhileMainBootsIsSentBackAsAFailedBoot(): void
    {
        $this->head = BootOutcome::failed('The server did not start.');

        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertSame(HeadAdmission::FailedBoot, $decision->admission);
        self::assertSame('The server did not start.', $decision->failedBoot?->reason);
    }

    public function testAFailedBootStartsNoRoundSoItBeatsTheApprovalsAGreenHeadWouldCollect(): void
    {
        $this->head = BootOutcome::failed('The server did not start.');

        self::assertFalse($this->gate()->admit($this->project(), $this->green())->startsRound());
    }

    public function testAHeadThatBootsKeepsItsGreenDecision(): void
    {
        $green = $this->green();

        self::assertSame($green, $this->gate()->admit($this->project(), $green));
    }

    public function testTheHeadIsBootedBeforeAnyReviewWithMainsHarness(): void
    {
        $this->gate()->admit($this->project(), $this->green());

        $boot = array_first(array_filter($this->asked, static fn (object $query): bool => $query instanceof BootHarnessAtMain));
        self::assertInstanceOf(BootHarnessAtMain::class, $boot);
        self::assertSame(str_repeat('b', 40), $boot->head->commit->hash);
        self::assertSame(str_repeat('f', 40), $boot->main->hash);
    }

    public function testAHeadWhoseBootCrashesStillGoesToReview(): void
    {
        $this->head = BootOutcome::crashed('composer could not run');

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
    }

    public function testAnEmptyLogTimeoutOnAGreenHeadAsksForOneRetryAMinuteLater(): void
    {
        $this->head = BootOutcome::failed(self::EMPTY_LOG_TIMEOUT);

        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertFalse($decision->startsRound());
        self::assertTrue($decision->goesBack());
        self::assertSame(self::EMPTY_LOG_TIMEOUT, $decision->failedBoot?->reason);
        self::assertSame('2026-11-13T10:01:00+00:00', $decision->readAgainAt?->format(DATE_ATOM));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failuresThatGetNoRetry(): iterable
    {
        yield 'a server exit with an empty log' => ['the server exited: the server log is empty'];
        yield 'an error answer with an empty log' => ['HTTP 500: the server log is empty'];
        yield 'a timeout with log output' => ['no answer within 30 seconds: PHP Fatal error: the cache cannot be warmed up.'];
        yield 'a timeout whose log names no reason' => ['no answer within 30 seconds: the server log names no reason'];
        yield 'a log line that quotes the wording' => ['no answer within 30 seconds: error: the server log is empty'];
        yield 'the harness time limit' => ['bin/instance passed its time limit of 180 seconds.'];
        yield 'a definite install failure' => ['composer install failed: the lock file does not match'];
        yield 'an install failure whose text quotes a refused download' => [self::REFUSED];
        yield 'the job time limit' => ['The boot job ended with timeout.'];
        yield 'the wording inside a longer reason' => ['bin/instance exited with an error; its status line: '.self::EMPTY_LOG_TIMEOUT];
    }

    #[DataProvider('failuresThatGetNoRetry')]
    public function testAnyOtherFailedBootGetsNoRetry(string $reason): void
    {
        $this->head = BootOutcome::failed($reason);

        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertSame([HeadAdmission::FailedBoot, $reason, null], [$decision->admission, $decision->failedBoot?->reason, $decision->readAgainAt]);
    }

    /**
     * @return iterable<string, array{HeadAdmission}>
     */
    public static function admissionsByAge(): iterable
    {
        yield 'read pending' => [HeadAdmission::Pending];
        yield 'read green after the lane read it pending' => [HeadAdmission::Green];
    }

    #[DataProvider('admissionsByAge')]
    public function testAHeadAdmittedByAgeGetsNoRetryForAnEmptyLogTimeout(HeadAdmission $read): void
    {
        $this->head = BootOutcome::failed(self::EMPTY_LOG_TIMEOUT);

        $decision = $this->gate()->admit($this->project(), $this->admittedByAge($read));

        self::assertSame([HeadAdmission::FailedBoot, self::EMPTY_LOG_TIMEOUT, null], [$decision->admission, $decision->failedBoot?->reason, $decision->readAgainAt]);
    }

    public function testAnOwedRetryThatBootsAdmitsTheHeadAndRunsItsCanaryOnce(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->head = BootOutcome::booted();
        $green = $this->green();

        self::assertSame($green, $this->gate()->admit($this->project(), $green));
        self::assertSame(2, $this->headBoots);
        self::assertCount(1, $this->canariesAt(str_repeat('b', 40)));
    }

    public function testASecondEmptyLogTimeoutSendsTheHeadBackWithBothReasonsAndNoFurtherRetry(): void
    {
        $this->failWithAnEmptyLogAndWait();

        $this->assertHandedBackBecause(self::EMPTY_LOG_TIMEOUT, $this->gate()->admit($this->project(), $this->green()));
    }

    public function testARetryThatFailsWithLogOutputSendsTheHeadBack(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->head = BootOutcome::failed('HTTP 500: PHP Fatal error');

        $this->assertHandedBackBecause('HTTP 500: PHP Fatal error', $this->gate()->admit($this->project(), $this->green()));
    }

    // Forced order of decision 3 of issue #5401, because a returned crash admits a head on its first boot.
    public function testARetryThatCrashesDoesNotAdmitTheHead(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->head = BootOutcome::crashed('composer could not run');

        $this->assertHandedBackBecause('the boot step crashed: composer could not run', $this->gate()->admit($this->project(), $this->green()));
        self::assertSame([], $this->canariesAt(str_repeat('b', 40)));
    }

    // Forced order of the other half of decision 3, because the gate's own fallback admits a head whose first boot throws.
    public function testARetryOnWhichTheGateThrowsDoesNotAdmitTheHead(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->busDown = true;

        $this->assertHandedBackBecause('the boot gate failed (RuntimeException)', $this->gate()->admit($this->project(), $this->green()));
        self::assertLoggedError('error', 'The boot gate failed on a promised retry of a head, so the head goes back.');
    }

    public function testARetryWhoseBootQueryThrowsDoesNotAdmitTheHead(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->headFails = new RuntimeException('The engine is gone.');

        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertFalse($decision->startsRound());
        self::assertStringContainsString('the boot step crashed: ', $decision->failedBoot->reason ?? '');
    }

    public function testAnOwedRetryDoesNotAdmitTheHeadWhenMainNoLongerBoots(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->mainCommit = new CommitId(str_repeat('e', 40));
        $this->main = BootOutcome::failed('main is broken');

        $this->assertHandedBackBecause('main does not boot now, so the head was not booted again', $this->gate()->admit($this->project(), $this->green()));
        self::assertSame(1, $this->headBoots);
    }

    public function testAnOwedRetryDoesNotAdmitTheHeadWhenMainsBootNowCrashes(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->mainCommit = new CommitId(str_repeat('e', 40));
        $this->main = BootOutcome::crashed('composer could not run');

        $this->assertHandedBackBecause('main does not boot now, so the head was not booted again', $this->gate()->admit($this->project(), $this->green()));
    }

    /**
     * @return iterable<string, array{BootOutcome}>
     */
    public static function resultsAfterWhichMainBootsAgain(): iterable
    {
        yield 'a refused download' => [BootOutcome::failedDownload(self::REFUSED)];
        yield 'a first timeout with an empty log' => [BootOutcome::failed(self::EMPTY_LOG_TIMEOUT)];
    }

    // Asked three times, because a wait that used up a retry would leave none for the head's own refusals below.
    #[DataProvider('resultsAfterWhichMainBootsAgain')]
    public function testAnOwedRetryIsKeptAndNotCountedWhileMainWaitsForItsNextBoot(BootOutcome $main): void
    {
        $this->refuseTheDownloadTimes(1);
        $this->mainCommit = new CommitId(str_repeat('e', 40));
        $this->main = $main;

        $waits = [$this->bootAndRecord(120), $this->bootAndRecord(60), $this->bootAndRecord(60)];
        $whileMainWaits = [$this->headBoots, count($this->linesOf(LedgerEventKind::HeadRed))];
        $this->main = BootOutcome::booted();

        self::assertSame(['2026-11-13T10:03:00+00:00', '2026-11-13T10:04:00+00:00', '2026-11-13T10:05:00+00:00'], $waits);
        self::assertSame([1, 1], $whileMainWaits);
        self::assertSame(
            ['2026-11-13T10:19:00+00:00', '2026-11-13T10:49:00+00:00', null],
            [$this->bootAndRecord(300), $this->bootAndRecord(600), $this->bootAndRecord(1800)],
        );
    }

    /**
     * @return iterable<string, array{BootOutcome}>
     */
    public static function answersThatEndTheWaitForMain(): iterable
    {
        yield 'the same timeout again' => [BootOutcome::failed(self::EMPTY_LOG_TIMEOUT)];
        yield 'a timeout with log output' => [BootOutcome::failed('no answer within 30 seconds: PHP Fatal error')];
        yield 'a crash' => [BootOutcome::crashed('composer could not run')];
    }

    // The last second of the back-off is asked too, because only then does the hand-back come from main's second boot; the crash carries the mark of the timeout before it, which must not pass for one.
    #[DataProvider('answersThatEndTheWaitForMain')]
    public function testAnOwedRetryEndsWithoutABootOfTheHeadWhenMainsSecondBootFailsToo(BootOutcome $second): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->mainCommit = new CommitId(str_repeat('e', 40));
        $this->main = BootOutcome::failed(self::EMPTY_LOG_TIMEOUT);
        $this->bootAndRecord();
        $this->main = $second;

        self::assertSame('2026-11-13T10:06:59+00:00', $this->bootAndRecord(299));
        $this->clock->modify('+1 second');
        $this->assertHandedBackBecause('main does not boot now, so the head was not booted again', $this->gate()->admit($this->project(), $this->green()));
        self::assertSame([1, 3], [$this->headBoots, count($this->bootedImages(BootHarness::class))]);
    }

    // Red CI between makes the watcher write the kept promise again, which must name the promised time and not the next look.
    public function testAKeptRetryWrittenAgainAfterRedCiStillCountsOnce(): void
    {
        $this->refuseTheDownloadTimes(1);
        $this->mainCommit = new CommitId(str_repeat('e', 40));
        $this->main = BootOutcome::failedDownload(self::REFUSED);
        $this->bootAndRecord(120);
        $this->record(new HeadDecision($this->green()->change, HeadAdmission::Red, $this->clock->now()->modify('+60 seconds')));

        $this->bootAndRecord(60);

        self::assertSame(['2026-11-13T10:02:00+00:00', '2026-11-13T10:03:00+00:00', '2026-11-13T10:02:00+00:00'], array_column($this->linesOf(LedgerEventKind::HeadRed), 'read_again_at'));
    }

    public function testAHeadWithoutAnOwedRetryIsReviewedUnbootedWhileMainsDownloadIsRefused(): void
    {
        $this->main = BootOutcome::failedDownload(self::REFUSED);
        $green = $this->green();

        self::assertSame($green, $this->gate()->admit($this->project(), $green));
        self::assertSame(0, $this->headBoots);
    }

    public function testAnOwedRetryDoesNotAdmitTheHeadWhenItsAuthorIsNoLongerTrusted(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->authorTrusted = false;

        $this->assertHandedBackBecause('its author is not trusted, or the trust check failed, so the head was not booted again', $this->gate()->admit($this->project(), $this->green()));
        self::assertSame([1, []], [$this->headBoots, $this->linesOf(LedgerEventKind::HeadBootSkipped)]);
    }

    public function testAnOwedRetryDoesNotAdmitAHeadTheLaneAdmittedByAge(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->head = BootOutcome::booted();

        $this->assertHandedBackBecause('the review lane admitted it by age before its CI finished, so the head was not booted again', $this->gate()->admit($this->project(), $this->admittedByAge(HeadAdmission::Pending)));
        self::assertSame(1, $this->headBoots);
    }

    public function testAHeadTheCloneCannotFetchOnItsRetryIsThrownAsTheWaitForItSoTheRetryIsStillOwed(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->headFails = new ForgeReadFailed('The head is not in the local repository.', 0, new HeadNotFetched(new CommitId(str_repeat('b', 40))));

        $this->expectException(HandlerFailedException::class);

        $this->gate()->admit($this->project(), $this->green());
    }

    public function testAHeadReadAgainBeforeItsRetryIsDueKeepsItsTimeAndIsNotBooted(): void
    {
        $this->failWithAnEmptyLogAndWait(59);

        $decision = $this->gate()->admit($this->project(), $this->green());
        $this->record($decision);

        self::assertSame('2026-11-13T10:01:00+00:00', $decision->readAgainAt?->format(DATE_ATOM));
        self::assertSame(1, $this->headBoots);
        self::assertCount(1, $this->linesOf(LedgerEventKind::HeadRed));
    }

    public function testAnExhaustedRetryAnswersTheSameFailureWithoutBootingAgain(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $final = $this->gate()->admit($this->project(), $this->green());
        $this->record($final);
        $this->head = BootOutcome::booted();

        self::assertEquals($final, $this->gate()->admit($this->project(), $this->green()));
        self::assertSame(2, $this->headBoots);
    }

    public function testRedCiBetweenTheFirstFailureAndItsRetryDoesNotForgetTheRetry(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->record(new HeadDecision($this->green()->change, HeadAdmission::Red, $this->clock->now()->modify('+60 seconds')));
        $this->head = BootOutcome::crashed('composer could not run');

        self::assertFalse($this->gate()->admit($this->project(), $this->green())->startsRound());
    }

    public function testAnotherHeadOfThePullRequestGetsARetryOfItsOwn(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->record($this->gate()->admit($this->project(), $this->green()));

        self::assertTrue($this->gate()->admit($this->project(), $this->green('c'))->isReadAgain());
    }

    public function testAHeadWhoseRetryLedToARoundIsJudgedAsBeforeAndGetsNoSecondRetry(): void
    {
        $this->failWithAnEmptyLogAndWait();
        new WatcherLedger($this->ledger)->roundQueued(new StartedRound('alpha', $this->green()->change, '019a7000-0000-7000-8000-000000000001'));

        $failed = $this->gate()->admit($this->project(), $this->green());
        $this->head = BootOutcome::crashed('composer could not run');

        self::assertSame([HeadAdmission::FailedBoot, self::EMPTY_LOG_TIMEOUT, null], [$failed->admission, $failed->failedBoot?->reason, $failed->readAgainAt]);
        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
    }

    public function testAHeadAlreadySentBackForAnotherBootFailureGetsNoRetryLater(): void
    {
        $this->head = BootOutcome::failed('HTTP 500: PHP Fatal error');
        $this->record($this->gate()->admit($this->project(), $this->green()));
        $this->head = BootOutcome::failed(self::EMPTY_LOG_TIMEOUT);

        self::assertFalse($this->gate()->admit($this->project(), $this->green())->isReadAgain());
    }

    public function testEachRefusedDownloadWaitsLongerThanTheOneBeforeUntilTheRetriesRunOut(): void
    {
        $this->head = BootOutcome::failedDownload(self::REFUSED);

        self::assertSame(
            ['2026-11-13T10:02:00+00:00', '2026-11-13T10:12:00+00:00', '2026-11-13T10:42:00+00:00', null],
            [$this->bootAndRecord(), $this->bootAndRecord(120), $this->bootAndRecord(600), $this->bootAndRecord(1800)],
        );
        self::assertSame(4, $this->headBoots);
    }

    public function testRefusedDownloadsUntilTheRetriesRunOutSendTheHeadBackNamingTheDownloadForGood(): void
    {
        $this->refuseTheDownloadTimes(3);
        $this->clock->modify('+1800 seconds');
        $final = $this->gate()->admit($this->project(), $this->green());
        $this->record($final);
        $this->head = BootOutcome::booted();

        self::assertSame([HeadAdmission::FailedBoot, self::REFUSED.'; the last of its 3 retries did not recover it: '.self::REFUSED, null], [$final->admission, $final->failedBoot?->reason, $final->readAgainAt]);
        self::assertEquals($final, $this->gate()->admit($this->project(), $this->green()));
        self::assertSame(4, $this->headBoots);
    }

    // Through the real BootResults, because its redaction builds the outcome anew and must not lose what earns the retry.
    public function testARefusedDownloadKeepsItsRetryWhenItsReasonIsScrubbedAndRedacted(): void
    {
        $this->head = BootOutcome::failedDownload("HTTP/2 429 \xFF https://user:synthetic-private-token@localhost/alpha.git");

        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertTrue($decision->isReadAgain());
        self::assertStringStartsWith('HTTP/2 429 ? ', $decision->failedBoot->reason ?? '');
        self::assertStringNotContainsString('synthetic-private-token', $decision->failedBoot->reason ?? '');
    }

    public function testALaterRetryThatBootsAdmitsTheHead(): void
    {
        $this->refuseTheDownloadTimes(2);
        $this->clock->modify('+600 seconds');
        $this->head = BootOutcome::booted();
        $green = $this->green();

        self::assertSame($green, $this->gate()->admit($this->project(), $green));
    }

    // The first promise's time has passed, so only the newest one may decide.
    public function testAHeadReadAgainBeforeItsSecondRetryIsDueKeepsThatTimeAndIsNotBooted(): void
    {
        $this->refuseTheDownloadTimes(2);
        $this->clock->modify('+599 seconds');

        self::assertSame('2026-11-13T10:12:00+00:00', $this->bootAndRecord());
        self::assertSame(2, $this->headBoots);
        self::assertCount(2, $this->linesOf(LedgerEventKind::HeadRed));
    }

    // Red CI between makes the watcher write the same promise again, which must not use up a retry.
    public function testAPromiseWrittenAgainAfterRedCiCountsOnce(): void
    {
        $this->refuseTheDownloadTimes(1);
        $this->record(new HeadDecision($this->green()->change, HeadAdmission::Red, $this->clock->now()->modify('+60 seconds')));
        $this->bootAndRecord();
        self::assertCount(3, $this->linesOf(LedgerEventKind::HeadRed));

        self::assertSame('2026-11-13T10:12:00+00:00', $this->bootAndRecord(120));
    }

    /**
     * @return iterable<string, array{BootOutcome, string}>
     */
    public static function definiteAnswersOfARetry(): iterable
    {
        yield 'a definite failure' => [BootOutcome::failed('composer install failed: the lock file does not match'), 'composer install failed: the lock file does not match'];
        yield 'an empty-log timeout' => [BootOutcome::failed(self::EMPTY_LOG_TIMEOUT), self::EMPTY_LOG_TIMEOUT];
        yield 'a crash' => [BootOutcome::crashed('composer could not run'), 'the boot step crashed: composer could not run'];
    }

    #[DataProvider('definiteAnswersOfARetry')]
    public function testAnyOtherAnswerOfALaterRetrySendsTheHeadBackAtOnce(BootOutcome $answer, string $why): void
    {
        $this->refuseTheDownloadTimes(2);
        $this->clock->modify('+600 seconds');
        $this->head = $answer;

        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertSame([HeadAdmission::FailedBoot, self::REFUSED.'; the last of its 2 retries did not recover it: '.$why, null], [$decision->admission, $decision->failedBoot?->reason, $decision->readAgainAt]);
    }

    public function testARefusedDownloadOnTheRetryOfAnEmptyLogTimeoutUsesTheSameBudget(): void
    {
        $this->failWithAnEmptyLogAndWait();
        $this->head = BootOutcome::failedDownload(self::REFUSED);

        self::assertSame(
            ['2026-11-13T10:11:00+00:00', '2026-11-13T10:41:00+00:00', null],
            [$this->bootAndRecord(), $this->bootAndRecord(600), $this->bootAndRecord(1800)],
        );
    }

    // A listing boots a reviewed head again, so without this its second refused download would park it, and with a fresh budget per round nothing would bound the retries.
    public function testAHeadWhoseRetryLedToARoundKeepsTheRestOfItsDownloadRetries(): void
    {
        $this->refuseTheDownloadTimes(1);
        $this->clock->modify('+120 seconds');
        new WatcherLedger($this->ledger)->roundQueued(new StartedRound('alpha', $this->green()->change, '019a7000-0000-7000-8000-000000000001'));

        self::assertSame(
            ['2026-11-13T10:12:00+00:00', '2026-11-13T10:42:00+00:00', null],
            [$this->bootAndRecord(), $this->bootAndRecord(600), $this->bootAndRecord(1800)],
        );
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function waysToHaveBeenSentBack(): iterable
    {
        yield 'at its first boot' => [false];
        yield 'after a retry that led to a round' => [true];
    }

    // Its lane entry is parked, so a promised retry would never be admitted.
    #[DataProvider('waysToHaveBeenSentBack')]
    public function testAHeadAlreadySentBackGetsNoRetryForARefusedDownload(bool $afterARound): void
    {
        if ($afterARound) {
            $this->refuseTheDownloadTimes(1);
            new WatcherLedger($this->ledger)->roundQueued(new StartedRound('alpha', $this->green()->change, '019a7000-0000-7000-8000-000000000001'));
        }

        $this->head = BootOutcome::failed('HTTP 500: PHP Fatal error');
        $this->bootAndRecord();
        $this->head = BootOutcome::failedDownload(self::REFUSED);

        self::assertNull($this->bootAndRecord());
    }

    #[DataProvider('admissionsByAge')]
    public function testAHeadAdmittedByAgeGetsNoRetryForARefusedDownload(HeadAdmission $read): void
    {
        $this->head = BootOutcome::failedDownload(self::REFUSED);

        self::assertNull($this->gate()->admit($this->project(), $this->admittedByAge($read))->readAgainAt);
    }

    public function testALedgerThatCannotSayWhetherARetryIsOwedLeavesTheHeadUnadmitted(): void
    {
        $unreadable = self::createStub(Ledger::class);
        $unreadable->method('readOfKindAbout')->willThrowException(new RuntimeException('The database is locked.'));
        $this->ledger = $unreadable;

        $this->expectException(RuntimeException::class);

        $this->gate()->admit($this->project(), $this->green());
    }

    public function testAHeadTheCloneCannotFetchYetIsThrownAsTheWaitForItAndStartsNoRound(): void
    {
        $missing = new CommitId(str_repeat('b', 40));
        $this->headFails = new ForgeReadFailed('The head is not in the local repository.', 0, new HeadNotFetched($missing));

        $this->expectException(HandlerFailedException::class);

        $this->gate()->admit($this->project(), $this->green());
    }

    public function testAHeadIsNotBootedAndGoesToReviewWhenMainFailsToBoot(): void
    {
        $this->main = BootOutcome::failed('main is broken');
        $this->head = BootOutcome::failed('The server did not start.');

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
        self::assertNotContains(BootHarnessAtMain::class, array_map(get_class(...), $this->asked));
    }

    public function testAHeadIsNotBootedAndGoesToReviewWhenMainsBootCrashes(): void
    {
        $this->main = BootOutcome::crashed('bin/instance is missing');
        $this->head = BootOutcome::failed('The server did not start.');

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
        self::assertNotContains(BootHarnessAtMain::class, array_map(get_class(...), $this->asked));
    }

    public function testACredentialInTheReasonOfAFailedHeadBootIsNotCarried(): void
    {
        $this->head = BootOutcome::failed('clone failed: https://user:synthetic-private-token@localhost/alpha.git');

        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertInstanceOf(FailedBoot::class, $decision->failedBoot);
        self::assertStringNotContainsString('synthetic-private-token', $decision->failedBoot->reason);
    }

    public function testAnUntrustedAuthorsHeadIsNotBootedAndKeepsItsGreenDecision(): void
    {
        $this->authorTrusted = false;
        $green = $this->green();

        self::assertSame($green, $this->gate()->admit($this->project(), $green));
        self::assertSame([], $this->asked);
    }

    public function testAnUntrustedAuthorsHeadThatWouldFailToBootStillGoesToReview(): void
    {
        $this->authorTrusted = false;
        $this->head = BootOutcome::failed('The server did not start.');

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
    }

    public function testAnUntrustedAuthorsSkippedBootIsRecordedWithItsCause(): void
    {
        $this->authorTrusted = false;

        $this->gate()->admit($this->project(), $this->green());

        $skipped = iterator_to_array($this->ledger->readOfKind(LedgerEventKind::HeadBootSkipped));
        self::assertCount(1, $skipped);
        self::assertSame(['project' => 'alpha', 'change' => '7', 'head' => str_repeat('b', 40), 'cause' => 'boot_skipped_untrusted_author'], json_decode($skipped[0]->event->payload, true));
    }

    public function testATrustedAuthorsHeadIsBootedAndRecordsNoSkippedBoot(): void
    {
        $this->gate()->admit($this->project(), $this->green());

        self::assertContains(BootHarnessAtMain::class, array_map(get_class(...), $this->asked));
        self::assertSame([], iterator_to_array($this->ledger->readOfKind(LedgerEventKind::HeadBootSkipped)));
    }

    public function testATrustCheckThatFailsBootsNothingAndTheReviewStillStarts(): void
    {
        $this->trustCheckDown = true;

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
        self::assertSame([], $this->asked);
        self::assertCount(1, iterator_to_array($this->ledger->readOfKind(LedgerEventKind::HeadBootSkipped)));
        self::assertLoggedError('warning', 'The pull request author counts as untrusted, because the trust check failed.');
    }

    public function testASkippedBootTheLedgerRefusesBootsNothingAndTheReviewStillStarts(): void
    {
        $this->authorTrusted = false;
        $refusing = self::createStub(Ledger::class);
        $refusing->method('readOfKindAbout')->willReturn(new RecordedEvents([]));
        $refusing->method('append')->willReturn(AppendResult::failed('The ledger is full.'));
        $this->ledger = $refusing;

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
        self::assertSame([], $this->asked);
        self::assertLoggedError('error', 'The boot gate failed, so the review starts without it.');
    }

    public function testMainsResultKeptForAnotherJobImageIsNotReusedSoMainBootsAgainInTheNewImage(): void
    {
        $this->gate()->admit($this->project(), $this->green());
        $this->images = ['alpha' => 'intakt-job/alpha:review-2'];

        $this->gate()->admit($this->project(), $this->green());

        self::assertCount(2, array_filter($this->asked, static fn (object $query): bool => $query instanceof BootHarness));
    }

    public function testMainsResultKeptForAnImageRebuiltUnderTheSameTagIsNotReusedSoMainBootsAgain(): void
    {
        $this->gate()->admit($this->project(), $this->green());
        $this->imageIds['intakt-job/alpha:review'] = self::REBUILT_IMAGE_ID;

        $this->gate()->admit($this->project(), $this->green());

        self::assertSame([self::IMAGE_ID, self::REBUILT_IMAGE_ID], $this->bootedImages(BootHarness::class));
    }

    public function testTheHeadBootsInTheImageIdMainsResultIsKeptFor(): void
    {
        $this->gate()->admit($this->project(), $this->green());

        self::assertSame([self::IMAGE_ID], $this->bootedImages(BootHarness::class));
        self::assertSame([self::IMAGE_ID], $this->bootedImages(BootHarnessAtMain::class));
    }

    public function testAProjectWithoutAReviewJobImageBootsMainAndItsHeadInTheDefaultBootImage(): void
    {
        $this->images = [];

        $this->gate()->admit($this->project(), $this->green());

        self::assertSame([self::BOOT_IMAGE_ID], $this->bootedImages(BootHarness::class));
        self::assertSame([self::BOOT_IMAGE_ID], $this->bootedImages(BootHarnessAtMain::class));
    }

    public function testAHeadOfAProjectWithoutAReviewJobImageThatFailsWhileMainBootsIsStillSentBack(): void
    {
        $this->images = [];
        $this->head = BootOutcome::failed('The server did not start.');

        self::assertSame(HeadAdmission::FailedBoot, $this->gate()->admit($this->project(), $this->green())->admission);
    }

    public function testAnImageTheEngineDoesNotKnowLogsAnErrorAndTheReviewStillStarts(): void
    {
        $this->imageIds = [];

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
        self::assertLoggedError('error', 'The boot gate failed, so the review starts without it.');
    }

    public function testMainsResultKeptForTheSameJobImageIsReusedWithoutBootingMainAgain(): void
    {
        $this->gate()->admit($this->project(), $this->green());

        $this->gate()->admit($this->project(), $this->green());

        self::assertCount(1, array_filter($this->asked, static fn (object $query): bool => $query instanceof BootHarness));
    }

    public function testAFreshBootPassOfMainRunsTheCanaryAtMainWithMainsHarness(): void
    {
        $this->gate()->admit($this->project(), $this->green());

        $atMain = $this->canariesAt(str_repeat('f', 40));
        self::assertCount(1, $atMain);
        self::assertSame(str_repeat('f', 40), $atMain[0]->harness->hash);
        self::assertSame('IntaktProbeCanary.php', $atMain[0]->probe->name);
    }

    public function testACachedBootPassOfMainRunsNoCanary(): void
    {
        $gate = $this->gate();
        $gate->admit($this->project(), $this->green());
        $this->asked = [];

        $gate->admit($this->project(), $this->green());

        self::assertSame([], $this->canariesAt(str_repeat('f', 40)));
        self::assertCount(1, $this->canariesAt(str_repeat('b', 40)));
    }

    public function testAPassingCanaryAfterTheHeadBootsKeepsProbesAvailable(): void
    {
        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertTrue($decision->startsRound());
        self::assertSame(str_repeat('f', 40), $this->canariesAt(str_repeat('b', 40))[0]->harness->hash);
        self::assertSame([], $this->linesOf(LedgerEventKind::ProbesUnavailable));
        self::assertSame([], $this->linesOf(LedgerEventKind::ProbePathBroken));
    }

    public function testACanaryThatFailsAtTheHeadAfterMainsOwnCanaryFailedMarksProbesUnavailableAndRaisesTheAlertAtTheHead(): void
    {
        $gate = $this->gate();
        $this->mainCanary = ProbeOutcome::ran(1, "the instance did not answer\nexit code: 1\n", 1.0);
        $gate->admit($this->project(), $this->green());
        $this->headCanary = ProbeOutcome::ran(1, "the instance did not answer\nexit code: 1\n", 1.0);

        $decision = $gate->admit($this->project(), $this->green());

        $reason = 'the canary probe ended with exit code 1 without its line: '."the instance did not answer\nexit code: 1";
        self::assertTrue($decision->startsRound());
        self::assertSame([['project' => 'alpha', 'change' => '7', 'head' => str_repeat('b', 40), 'reason' => $reason]], $this->linesOf(LedgerEventKind::ProbesUnavailable));
        self::assertContains(['project' => 'alpha', 'change' => '7', 'head' => str_repeat('b', 40), 'reason' => $reason], $this->linesOf(LedgerEventKind::ProbePathBroken));
    }

    public function testACanaryFailureCutInsideAKeyIsStoredWithheld(): void
    {
        $gate = $this->gate();
        $tail = "...AAAA\n-----END RSA PRIVATE KEY-----";
        $this->mainCanary = ProbeOutcome::pathBroken($tail)->cutAfter('x', $tail);
        $gate->admit($this->project(), $this->green());
        $this->headCanary = $this->mainCanary;
        $gate->admit($this->project(), $this->green());

        $stored = json_encode($this->linesOf(LedgerEventKind::ProbePathBroken), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('withheld', $stored);
        self::assertStringNotContainsString('AAAA', $stored);
    }

    public function testAPassingCanaryCutInsideAKeyStaysPassing(): void
    {
        $tail = "...AAAA\n-----END RSA PRIVATE KEY-----\n".ProbeCanary::KNOWN_LINE."\nexit code: 0\n";
        $this->mainCanary = ProbeOutcome::ran(0, $tail, 1.0)->cutAfter('x', $tail);
        $this->headCanary = $this->mainCanary;
        $this->gate()->admit($this->project(), $this->green());

        self::assertSame([], $this->linesOf(LedgerEventKind::ProbePathBroken));
    }

    public function testAFailedHeadCanaryComparesWithMainsStoredCanaryInsteadOfRunningItAgain(): void
    {
        $gate = $this->gate();
        $gate->admit($this->project(), $this->green());
        $this->asked = [];
        $this->headCanary = ProbeOutcome::ran(1, "the instance did not answer\nexit code: 1\n", 1.0);
        $this->mainCanary = ProbeOutcome::ran(1, "main would fail now\nexit code: 1\n", 1.0);

        $gate->admit($this->project(), $this->green());

        self::assertSame([], $this->canariesAt(str_repeat('f', 40)));
        self::assertCount(1, $this->linesOf(LedgerEventKind::ProbesUnavailable));
        self::assertSame([], $this->linesOf(LedgerEventKind::ProbePathBroken));
    }

    // The ledger is emptied, because that is how a worker that stopped before it stored main's canary outcome leaves it; its claim then needs to be taken over once older than its hold.
    public function testAFailedHeadCanaryRunsMainsCanaryOnceWhenNoneIsStoredAndMainsClaimIsOlderThanItsHold(): void
    {
        $this->gate()->admit($this->project(), $this->green());
        $this->ledger = new DashboardLedger();
        $this->asked = [];
        $this->headCanary = ProbeOutcome::ran(1, "the instance did not answer\nexit code: 1\n", 1.0);
        $this->mainCanary = $this->headCanary;
        $this->clock->modify('+21 minutes');

        $this->gate()->admit($this->project(), $this->green());

        self::assertCount(1, $this->canariesAt(str_repeat('f', 40)));
        self::assertCount(2, $this->linesOf(LedgerEventKind::ProbePathBroken));
    }

    // Forced order, because the window is narrow in a real run: the second worker boots a head on main's stored pass and its head canary fails while the first worker's main canary still runs.
    /**
     * @return iterable<string, array{ProbeOutcome}>
     */
    public static function headCanaryFailures(): iterable
    {
        yield 'a failing run' => [ProbeOutcome::ran(1, "the instance did not answer\nexit code: 1\n", 1.0)];
        yield "main's lock file" => [ProbeOutcome::mainLockFailed('composer install failed')];
    }

    // One alert at main and one at a head, because only the first worker's head reads main's stored failure; the head run during main's canary raises none.
    #[DataProvider('headCanaryFailures')]
    public function testAHeadCanaryThatFailsWhileMainsCanaryRunsInAnotherWorkerRunsMainsCanaryOnceWithOneAlert(ProbeOutcome $head): void
    {
        $this->mainCanary = ProbeOutcome::ran(1, "the instance did not answer\nexit code: 1\n", 1.0);
        $this->duringMainCanary = function () use ($head): void {
            $this->headCanary = $head;
            $this->gate()->admit($this->project(), $this->green());
        };

        $this->gate()->admit($this->project(), $this->green());

        self::assertNull($this->duringMainCanary);
        self::assertCount(1, $this->canariesAt(str_repeat('f', 40)));
        self::assertCount(2, $this->canariesAt(str_repeat('b', 40)));
        self::assertSame([0, 1], array_map(static fn (array $line): int => (int) array_key_exists('change', $line), $this->linesOf(LedgerEventKind::ProbePathBroken)));
        self::assertCount(2, $this->linesOf(LedgerEventKind::ProbesUnavailable));
    }

    public function testMainsCanaryThatPassedIsStoredWithItsBootKey(): void
    {
        $this->gate()->admit($this->project(), $this->green());

        self::assertSame([['project' => 'alpha', 'main' => str_repeat('f', 40), 'tool_fingerprint' => $this->toolFingerprint()]], $this->linesOf(LedgerEventKind::MainCanaryPassed));
    }

    public function testMainsFailedCanaryOfAnotherToolFingerprintRaisesNoAlertForAHead(): void
    {
        new WatcherLedger($this->ledger)->probePathBrokenAtMain(new BootKey('alpha', new CommitId(str_repeat('f', 40)), 'boot-tools-0'), 'an older tool failed');
        $this->headCanary = ProbeOutcome::ran(1, "the instance did not answer\nexit code: 1\n", 1.0);

        $this->gate()->admit($this->project(), $this->green());

        self::assertCount(1, $this->linesOf(LedgerEventKind::ProbePathBroken));
    }

    public function testACanaryThatFailsOnlyAtTheHeadMarksProbesUnavailableWithoutAnAlert(): void
    {
        $this->headCanary = ProbeOutcome::ran(0, "a line of the head's own bootstrap\nexit code: 0\n", 1.0);

        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertTrue($decision->startsRound());
        self::assertCount(1, $this->linesOf(LedgerEventKind::ProbesUnavailable));
        self::assertSame([], $this->linesOf(LedgerEventKind::ProbePathBroken));
    }

    public function testAComposerFailureOnMainsLockFileAlertsWithoutAskingMainsCanaryAgain(): void
    {
        $this->headCanary = ProbeOutcome::mainLockFailed('composer install failed: the registry did not answer');

        $this->gate()->admit($this->project(), $this->green());

        self::assertSame('composer install failed: the registry did not answer', $this->linesOf(LedgerEventKind::ProbePathBroken)[0]['reason'] ?? null);
        self::assertCount(1, $this->linesOf(LedgerEventKind::ProbesUnavailable));
        self::assertCount(1, $this->canariesAt(str_repeat('f', 40)));
    }

    public function testAComposerFailureOnTheHeadsOwnLockFileMarksProbesUnavailableWithoutAnAlert(): void
    {
        $this->headCanary = ProbeOutcome::headLockFailed('composer install failed: the lock file does not match');

        $this->gate()->admit($this->project(), $this->green());

        self::assertSame('composer install failed: the lock file does not match', $this->linesOf(LedgerEventKind::ProbesUnavailable)[0]['reason'] ?? null);
        self::assertSame([], $this->linesOf(LedgerEventKind::ProbePathBroken));
    }

    public function testAFailingCanaryAfterMainsFreshBootRaisesTheAlertAtMain(): void
    {
        $this->mainCanary = ProbeOutcome::pathBroken('bin/probe passed its time limit of 240 seconds.');

        $this->gate()->admit($this->project(), $this->green());

        self::assertContains(['project' => 'alpha', 'main' => str_repeat('f', 40), 'tool_fingerprint' => $this->toolFingerprint(), 'reason' => 'bin/probe passed its time limit of 240 seconds.'], $this->linesOf(LedgerEventKind::ProbePathBroken));
    }

    public function testTheHeadsCanaryRunsWithinAFreshBudgetForItsReview(): void
    {
        $this->gate()->admit($this->project(), $this->green());

        self::assertEquals(ProbeBudget::forOneReview(), $this->canariesAt(str_repeat('b', 40))[0]->budget);
    }

    public function testAHeadThatFailsOrCrashesItsBootRunsNoCanary(): void
    {
        $this->head = BootOutcome::crashed('composer could not run');

        $this->gate()->admit($this->project(), $this->green());

        self::assertSame([], $this->canariesAt(str_repeat('b', 40)));
    }

    public function testAProbeQueryThatThrowsMarksProbesUnavailableAndTheReviewStillStarts(): void
    {
        $this->canaryThrows = true;

        $decision = $this->gate()->admit($this->project(), $this->green());

        self::assertTrue($decision->startsRound());
        self::assertSame('RuntimeException: The probe step is down.', $this->linesOf(LedgerEventKind::ProbesUnavailable)[0]['reason'] ?? null);
    }

    public function testACredentialInACanarysOutputIsNotRecorded(): void
    {
        $this->headCanary = ProbeOutcome::pathBroken('clone failed: https://user:synthetic-private-token@localhost/alpha.git');

        $this->gate()->admit($this->project(), $this->green());

        self::assertStringNotContainsString('synthetic-private-token', (string) json_encode($this->linesOf(LedgerEventKind::ProbesUnavailable)));
    }

    public function testACanaryTheLedgerRefusesLogsAnErrorAndTheHeadStillGoesToReview(): void
    {
        $this->headCanary = ProbeOutcome::pathBroken('bin/probe is a binary file of 12 bytes, not a harness.');
        $refusing = self::createStub(Ledger::class);
        $refusing->method('readOfKindAbout')->willReturn(new RecordedEvents([]));
        $refusing->method('append')->willReturn(AppendResult::failed('The ledger is full.'));
        $this->ledger = $refusing;

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
        self::assertLoggedErrors(2, 'The probe canary could not be recorded, so the review goes on without it.');
    }

    public function testTheWatchersGateInTheContainerIsTheBootGate(): void
    {
        self::assertInstanceOf(BootGate::class, self::getContainer()->get(HeadGate::class));
    }

    public function testAGateThatThrowsLogsAnErrorAndTheReviewStillStarts(): void
    {
        $this->busDown = true;

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
        self::assertLoggedError('error', 'The boot gate failed, so the review starts without it.');
    }

    public function testAMainCommitQueryThatAnswersNoCommitLogsAnErrorAndTheReviewStillStarts(): void
    {
        $this->mainCommit = 'main';

        self::assertTrue($this->gate()->admit($this->project(), $this->green())->startsRound());
        self::assertLoggedError('error', 'The boot gate failed, so the review starts without it.');
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->entities = $entities;
        $this->main = BootOutcome::booted();
        $this->head = BootOutcome::booted();
        $this->mainCommit = new CommitId(str_repeat('f', 40));
        $this->clock = new MockClock('2026-11-13T10:00:00+00:00');
        $this->mainCanary = ProbeOutcome::ran(0, ProbeCanary::KNOWN_LINE."\nexit code: 0\n", 1.0);
        $this->headCanary = $this->mainCanary;
    }

    // Recorded as the watcher records the first failure, because the gate reads an owed retry only from the ledger.
    private function failWithAnEmptyLogAndWait(int $seconds = 60): void
    {
        $this->head = BootOutcome::failed(self::EMPTY_LOG_TIMEOUT);
        $this->record($this->gate()->admit($this->project(), $this->green()));
        $this->clock->modify(sprintf('+%d seconds', $seconds));
    }

    private function refuseTheDownloadTimes(int $times): void
    {
        $this->head = BootOutcome::failedDownload(self::REFUSED);

        foreach (array_slice([0, 120, 600], 0, $times) as $wait) {
            $this->bootAndRecord($wait);
        }
    }

    private function bootAndRecord(int $afterSeconds = 0): ?string
    {
        $this->clock->modify(sprintf('+%d seconds', $afterSeconds));
        $decision = $this->gate()->admit($this->project(), $this->green());
        $this->record($decision);

        return $decision->readAgainAt?->format(DATE_ATOM);
    }

    private function record(HeadDecision $decision): void
    {
        new WatcherLedger($this->ledger)->headDecided('alpha', $decision);
    }

    private function assertHandedBackBecause(string $why, HeadDecision $decision): void
    {
        self::assertSame([HeadAdmission::FailedBoot, self::EMPTY_LOG_TIMEOUT.'; its one retry did not recover it: '.$why, null], [$decision->admission, $decision->failedBoot?->reason, $decision->readAgainAt]);
    }

    private function toolFingerprint(): string
    {
        return BootGate::BOOT_TOOLS.' '.hash('sha256', self::IMAGE_ID);
    }

    private function gate(): BootGate
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(fn (object $query): Envelope => new Envelope($query, [new HandledStamp($this->answer($query), 'handler')]));
        $redactor = self::getContainer()->get(Redactor::class);
        self::assertInstanceOf(Redactor::class, $redactor);
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $logger = new RecordingLogger(LogRecords::ofThisRun() ?? self::fail('No log records.'));
        $results = new BootResults($bus, $this->entities, $this->clock, new WatcherLedger(new DashboardLedger()), $redactor, $logger, $doctrine, new LockFactory(new InMemoryStore()));

        return new BootGate($bus, $this->authors(), $results, new WatcherLedger($this->ledger), $logger, $this->jobImages(), new ProbeCanaries($bus, new WatcherLedger($this->ledger), $redactor, $logger, new MainCanaryClaims($this->entities, $this->clock)), new BootRetries($this->ledger), $this->clock, $this->images, 'intakt-boot');
    }

    /**
     * @param class-string<BootHarness|BootHarnessAtMain> $kind
     *
     * @return list<?string>
     */
    private function bootedImages(string $kind): array
    {
        $boots = array_values(array_filter($this->asked, static fn (object $query): bool => $query instanceof $kind));

        return array_map(static fn (BootHarness|BootHarnessAtMain $boot): string => $boot instanceof BootHarness ? $boot->at->image : $boot->head->image, $boots);
    }

    private function answer(object $query): CommitId|BootOutcome|ProbeOutcome|string
    {
        $this->asked[] = $query;
        $this->headBoots += (int) ($query instanceof BootHarnessAtMain);

        if ($this->busDown) {
            throw new RuntimeException('The query bus is down.');
        }

        return match (true) {
            $query instanceof MainCommit => $this->mainCommit,
            $query instanceof BootHarness => $this->main,
            $this->headFails instanceof Throwable => throw new HandlerFailedException(new Envelope($query), [$this->headFails]),
            $query instanceof RunProbe => $this->canaryAnswerTo($query),
            default => $this->head,
        };
    }

    private function canaryAnswerTo(RunProbe $query): ProbeOutcome
    {
        if ($this->canaryThrows) {
            throw new RuntimeException('The probe step is down.');
        }

        if ($query->at->commit->hash !== $query->harness->hash) {
            return $this->headCanary;
        }

        $during = $this->duringMainCanary;
        $this->duringMainCanary = null;

        if ($during instanceof Closure) {
            $during();
        }

        return $this->mainCanary;
    }

    /**
     * @return list<RunProbe>
     */
    private function canariesAt(string $commit): array
    {
        return array_values(array_filter($this->asked, static fn (object $query): bool => $query instanceof RunProbe && $commit === $query->at->commit->hash));
    }

    /**
     * @return list<array<mixed>>
     */
    private function linesOf(LedgerEventKind $kind): array
    {
        return array_map(static fn (RecordedEvent $line): array => (array) json_decode($line->event->payload, true), array_values(iterator_to_array($this->ledger->readOfKind($kind))));
    }

    private function authors(): AuthorTrust
    {
        $authors = self::createStub(AuthorTrust::class);
        $authors->method('isAuthorTrusted')->willReturnCallback(fn (): bool => $this->trustCheckDown ? throw new RuntimeException('The permission API is down.') : $this->authorTrusted);

        return $authors;
    }

    // Read at each call, because a test rebuilds a tag between two admissions; a tag missing from the map stands for an image the engine does not know.
    private function jobImages(): JobImages
    {
        $images = self::createStub(JobImages::class);
        $images->method('idOf')->willReturnCallback(fn (string $image): string => $this->imageIds[$image] ?? throw DockerEngineFailed::refused('images/json', 404, 'No such image: '.$image));

        return $images;
    }

    private function project(): WatchedProject
    {
        return new WatchedProject('alpha', new ChangeSource('/repos/alpha', 'main'), 'Review it.', new RecordedTitle(), new TrustedAuthors());
    }

    private function admittedByAge(HeadAdmission $read): HeadDecision
    {
        return new HeadDecision($this->green()->change, $read)->startingByAge($this->clock->now()->modify('+60 seconds'));
    }

    private function green(string $commit = 'b'): HeadDecision
    {
        return new HeadDecision(new OpenChange(new ChangeId('7'), new CommitId(str_repeat($commit, 40)), new MockClock('2026-11-13T10:00:00+00:00')->now()), HeadAdmission::Green);
    }
}
