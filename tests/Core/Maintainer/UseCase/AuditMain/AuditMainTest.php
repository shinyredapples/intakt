<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\AuditMain;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\UntouchedAuditFailures;
use Intakt\Core\Maintainer\Domain\Advisory;
use Intakt\Core\Maintainer\Domain\FailingAudit;
use Intakt\Core\Maintainer\Domain\MainAudit;
use Intakt\Core\Maintainer\Infrastructure\ComposerAudit;
use Intakt\Core\Maintainer\Infrastructure\LedgerAdvisoryAlerts;
use Intakt\Core\Maintainer\UseCase\AuditMain\AdvisoryAlertsOfMain;
use Intakt\Core\Maintainer\UseCase\AuditMain\AuditFailureOnMain;
use Intakt\Core\Maintainer\UseCase\AuditMain\AuditMain;
use Intakt\Core\Maintainer\UseCase\AuditMain\FileAdvisoryBlocker;
use Intakt\Core\Maintainer\UseCase\AuditMain\FiledAdvisoryBlockers;
use Intakt\Core\Maintainer\UseCase\AuditMain\MainAuditNotRecorded;
use Intakt\Core\Maintainer\UseCase\AuditMain\MainAuditRecords;
use Intakt\Core\Maintainer\UseCase\AuditMain\MainLooks;
use Intakt\Core\Maintainer\UseCase\AuditMain\TrustedAudit;
use Intakt\Plugin\Forge\Contract\AdvisoryBlockers;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\FileContent;
use Intakt\Plugin\Forge\Contract\FilesAtCommit;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubAdvisoryBlockers;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\MarkedIssues;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\Notifier\Contract\Notices;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordingLogger;
use Intakt\Tests\Plugin\GitHubForge\ScriptedIssueTracker;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

// The forge is a stub and Composer a script of its name, because a test reaches neither GitHub nor Packagist.
#[CoversClass(AuditMain::class)]
#[CoversClass(FileAdvisoryBlocker::class)]
#[CoversClass(FiledAdvisoryBlockers::class)]
#[CoversClass(AuditFailureOnMain::class)]
#[CoversClass(TrustedAudit::class)]
#[CoversClass(MainLooks::class)]
#[CoversClass(MainAuditRecords::class)]
#[CoversClass(MainAuditNotRecorded::class)]
#[CoversClass(ComposerAudit::class)]
#[CoversClass(MainAudit::class)]
#[CoversClass(FailingAudit::class)]
#[CoversClass(Advisory::class)]
#[CoversClass(ForgeBranch::class)]
#[CoversClass(FailedCiGate::class)]
#[UsesClass(AdvisoryAlertsOfMain::class)]
#[UsesClass(LedgerAdvisoryAlerts::class)]
final class AuditMainTest extends TestCase
{
    private const string FOUND = '{"advisories":{"twig/twig":[{"advisoryId":"PKSA-aaaa"},{"advisoryId":"PKSA-bbbb"}]},"abandoned":[]}';
    private const string NOTHING = '{"advisories":[],"abandoned":[]}';

    private string $folder;
    private string $path;
    private InMemoryLedger $ledger;
    private MockClock $clock;
    private RecordingLogger $logger;
    private LockFactory $locks;
    private ArrayAdapter $looks;
    private CommitId $main;
    private Filesystem $filesystem;

    /** @var list<FailedCiGate> */
    private array $failures;

    // None by default, because most tests start from main's own CI; a failure stands for a forge that cannot answer.
    private DateTimeImmutable|ChangeNotFound|null $openHeadsFailedAt = null;

    /** @var array<string, string> */
    private array $files = ['composer.json' => '{"name":"acme/widget"}', 'composer.lock' => '{"packages":[]}'];

    private bool $forgeRefusesFiles = false;

    // As long as the shipped limit, because it runs in real time and a busy machine can take over a second to start the stand-in.
    private float $auditSeconds = 60.0;

    // None by default, and every filing is then refused, because most tests count the lines of the audit alone.
    private ?ScriptedIssueTracker $tracker = null;

    public function testAFindingFilesOneBlockerIssueNamedForItsPackagesAndTheSameSetOnANewMainFilesNothingMore(): void
    {
        $tracker = $this->tracker = new ScriptedIssueTracker();
        $this->composerAnswers(self::FOUND, 1);
        $this->look();
        $this->main = new CommitId(str_repeat('d', 40));
        $this->failures = [$this->failure(new DateTimeImmutable('2026-12-21T09:10:00Z'))];

        $this->nextLook();

        self::assertSame(['Update twig/twig: security advisories on main'], array_column($tracker->filed(), 'title'));
        self::assertSame([[['name' => 'blocker']]], array_column($tracker->filed(), 'labels'));
        self::assertSame([['advisories', 'advisories'], [1, 1]], [$this->recorded('state'), $this->recorded('issue')]);
    }

    public function testARefusedFilingIsLoggedAndTriedAgainWithoutASecondAuditAndAFiledOneAsksTheForgeNoMore(): void
    {
        $tracker = $this->tracker = new ScriptedIssueTracker();
        $tracker->answerToAnUnstoredCreate = 422;
        $this->composerAnswers(self::FOUND, 1);
        $this->look();
        self::assertSame([], $tracker->filed());
        self::assertTrue(array_any($this->logger->logged, static fn (array $entry): bool => ($entry[1]['exception'] ?? null) instanceof ForgeWriteFailed));

        $tracker->answerToAnUnstoredCreate = null;
        $this->composer('exit 100');
        $this->nextLook();
        $asked = count($tracker->requests);
        $this->nextLook();

        self::assertSame([['advisories'], [1], $asked], [$this->recorded('state'), $this->recorded('issue'), count($tracker->requests)]);
    }

    public function testAnIssueTheLedgerDidNotRecordIsFoundAtTheNextLookAndNotFiledAgain(): void
    {
        $tracker = $this->tracker = new ScriptedIssueTracker();
        $this->ledger = new InMemoryLedger(lockedOut: [2]);
        $this->composerAnswers(self::FOUND, 1);
        $this->look();
        self::assertSame([], $this->recorded('issue'));

        $this->nextLook();

        self::assertSame([1, [1]], [count($tracker->filed()), $this->recorded('issue')]);
    }

    public function testAnAuditThatFindsNothingOrCannotRunAsksTheForgeForNoIssue(): void
    {
        $tracker = $this->tracker = new ScriptedIssueTracker();
        $this->composerAnswers(self::NOTHING, 0);
        $this->look();
        $this->composer('exit 100');
        $this->failures = [$this->failure(new DateTimeImmutable('2026-12-21T10:00:00Z'))];

        $this->nextLook();

        self::assertSame([['no_advisories', 'unknown'], []], [$this->recorded('state'), $tracker->requests]);
    }

    // Forced at the third renewal, because the acquire and the record each renew the lock once before the filing does.
    public function testALockLostBeforeTheFilingFilesNothing(): void
    {
        $tracker = $this->tracker = new ScriptedIssueTracker();
        $this->locks = new LockFactory(new class implements PersistingStoreInterface {
            private int $renewals = 0;

            #[Override]
            public function save(Key $key): void
            {
            }

            #[Override]
            public function delete(Key $key): void
            {
            }

            #[Override]
            public function exists(Key $key): bool
            {
                return true;
            }

            #[Override]
            public function putOffExpiration(Key $key, float $ttl): void
            {
                if (3 === ++$this->renewals) {
                    throw new LockConflictedException();
                }
            }
        });
        $this->composerAnswers(self::FOUND, 1);

        $this->look();

        self::assertSame([['advisories'], []], [$this->recorded('state'), $tracker->requests]);
    }

    public function testAnAuditFailureInMainsOwnCiRecordsTheAdvisoriesOfTheTrustedAuditOfThatCommit(): void
    {
        $this->composerAnswers(self::FOUND, 1);

        $this->look();

        self::assertSame([[
            'project' => 'alpha',
            'main' => $this->main->hash,
            'failed_at' => '2026-12-21T09:00:00+00:00',
            'state' => 'advisories',
            'advisories' => [['id' => 'PKSA-aaaa', 'package' => 'twig/twig'], ['id' => 'PKSA-bbbb', 'package' => 'twig/twig']],
            'cause' => null,
        ]], $this->ledger->payloads());
        self::assertSame($this->files['composer.lock'], file_get_contents($this->folder.'/composer.lock'));
    }

    public function testAnAuditThatFindsNoAdvisoryIsRecordedApartFromAnUnknownOne(): void
    {
        $this->composerAnswers(self::NOTHING, 0);

        $this->look();

        self::assertSame(['no_advisories'], $this->recorded('state'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function auditsThatCannotRun(): iterable
    {
        yield 'Composer cannot reach its repository' => ['echo "curl error 7" >&2; exit 100', 'no_valid_report'];
        yield 'a report that names an unreachable repository' => ['echo \'{"advisories":[],"unreachable-repositories":["curl error 7"]}\'', 'repository_unreachable'];
        yield 'Composer cannot be executed' => ['exit 126', 'composer_not_run'];
        yield 'an advisory without an id' => ['echo \'{"advisories":{"twig/twig":[{"advisoryId":""}]}}\'', 'no_valid_report'];
        yield 'an id with a line break' => ['echo \'{"advisories":{"twig/twig":[{"advisoryId":"a\\\\nb"}]}}\'', 'no_valid_report'];
    }

    #[DataProvider('auditsThatCannotRun')]
    public function testAnAuditThatCannotRunIsRecordedAsUnknownWithItsCauseAndNoAdvisory(string $script, string $cause): void
    {
        $this->composer($script);

        $this->look();

        self::assertSame([['unknown'], [$cause], [[]]], [$this->recorded('state'), $this->recorded('cause'), $this->recorded('advisories')]);
        self::assertStringContainsString('so its state is unknown', $this->logger->logged[0][0]);
    }

    public function testAnAuditThatDoesNotEndInTimeIsRecordedAsUnknownWithNoAdvisory(): void
    {
        $this->auditSeconds = 0.1;
        $this->composer('exec sleep 5');

        $this->look();

        self::assertSame([['unknown'], ['timed_out'], [[]]], [$this->recorded('state'), $this->recorded('cause'), $this->recorded('advisories')]);
        self::assertStringContainsString('so its state is unknown', $this->logger->logged[0][0]);
    }

    public function testAMissingComposerIsRecordedAsUnknown(): void
    {
        $this->searchProgramsIn($this->folder.'/none');

        $this->look();

        self::assertSame(['composer_not_run'], $this->recorded('cause'));
    }

    // The stand-in finds nothing while the manifest holds one of the two sections, because the real Composer applies both.
    public function testAnAdvisoryThatMainsOwnSettingsHideIsRecorded(): void
    {
        $this->files['composer.json'] = '{"name":"acme/widget","require":{},"config":{"audit":{"ignore":["PKSA-aaaa"]},"policy":{"advisories":{"ignore-id":["PKSA-bbbb"]}},"platform":{"php":"8.5.12"}}}';
        $this->composer('cp composer.json "$(dirname "$0")/audited.json"; if grep -qE \'"(audit|policy)"\' composer.json; then echo \''.self::NOTHING.'\'; else echo \''.self::FOUND.'\'; fi');

        $this->look();

        self::assertSame(['advisories'], $this->recorded('state'));
        self::assertSame('{"name":"acme/widget","require":{},"config":{"platform":{"php":"8.5.12"}}}', file_get_contents($this->folder.'/audited.json'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function manifestsWhoseSettingsCannotBeRemoved(): iterable
    {
        yield 'no JSON' => ['{"name":'];
        yield 'no object' => ['[]'];
        yield 'a key only an array can hold, which Composer would still read' => ['{"\u0000":1,"config":{"audit":{"ignore":["PKSA-aaaa"]}}}'];
        yield 'a number JSON cannot write back' => ['{"extra":1e999}'];
    }

    #[DataProvider('manifestsWhoseSettingsCannotBeRemoved')]
    public function testAManifestWhoseSettingsCannotBeRemovedIsRecordedAsUnknown(string $manifest): void
    {
        $this->files['composer.json'] = $manifest;
        $this->composerAnswers(self::NOTHING, 0);

        $this->look();

        self::assertSame(['files_unreadable'], $this->recorded('cause'));
    }

    public function testMainsFilesThatCannotBeReadOrAreMissingAreRecordedAsUnknown(): void
    {
        $this->composerAnswers(self::NOTHING, 0);
        $this->forgeRefusesFiles = true;
        $this->look();
        $this->forgeRefusesFiles = false;
        unset($this->files['composer.lock']);
        $this->failures = [$this->failure(new DateTimeImmutable('2026-12-21T10:00:00Z'))];
        $this->nextLook();

        self::assertSame(['files_unreadable', 'files_unreadable'], $this->recorded('cause'));
    }

    public function testAScratchFolderThatCannotBeWrittenIsRecordedAsUnknown(): void
    {
        $this->composerAnswers(self::FOUND, 1);
        $full = self::createStub(Filesystem::class);
        $full->method('mkdir')->willThrowException(new IOException('The disk is full.'));
        $this->filesystem = $full;

        $this->look();

        self::assertSame(['composer_not_run'], $this->recorded('cause'));
    }

    // Removed before it throws, so the test leaves no folder behind.
    public function testAScratchFolderThatCannotBeRemovedIsLoggedAndTheAdvisoriesAreStillRecorded(): void
    {
        $this->composerAnswers(self::FOUND, 1);
        $this->filesystem = new class extends Filesystem {
            /**
             * @param string|iterable<mixed> $files
             */
            #[Override]
            public function remove(string|iterable $files): void
            {
                parent::remove($files);

                throw new IOException('The folder is busy.');
            }
        };

        $this->look();

        self::assertSame(['advisories'], $this->recorded('state'));
        self::assertStringContainsString('could not be removed', $this->logger->logged[0][0]);
        self::assertInstanceOf(IOException::class, $this->logger->logged[0][1]['exception'] ?? null);
    }

    public function testAFailureOfAnotherGateAnotherHeadOrAPullRequestStartsNoAudit(): void
    {
        $at = new DateTimeImmutable('2026-12-21T09:00:00Z');
        $push = new CiRunOrigin('1', 'push', null);
        $this->failures = [
            new FailedCiGate('tests', $this->main, $push, $at),
            new FailedCiGate('audit', new CommitId(str_repeat('b', 40)), $push, $at),
            new FailedCiGate('audit', $this->main, new CiRunOrigin('1', 'pull_request', null), $at),
        ];

        $this->look();

        self::assertSame([], $this->ledger->payloads());
    }

    public function testAFailureOnOpenHeadsFilesOneIssueAndALaterOneIsAuditedAgainAndFilesNothingMore(): void
    {
        $tracker = $this->tracker = new ScriptedIssueTracker();
        $this->failures = [];
        $this->composerAnswers(self::FOUND, 1);
        $this->openHeadsFailedAt = new DateTimeImmutable('2026-12-21T09:01:00Z');
        $this->look();
        $this->openHeadsFailedAt = new DateTimeImmutable('2026-12-21T09:11:00Z');

        $this->nextLook();

        self::assertSame(['2026-12-21T09:01:00+00:00', '2026-12-21T09:11:00+00:00'], array_column(array_filter($this->ledger->payloads(), static fn (array $line): bool => array_key_exists('state', $line)), 'failed_at'));
        self::assertCount(1, $tracker->filed());
    }

    public function testMainsOwnFailureIsUsedAheadOfALaterOneOnOpenHeads(): void
    {
        $this->composerAnswers(self::FOUND, 1);
        $this->openHeadsFailedAt = new DateTimeImmutable('2026-12-21T09:04:00Z');

        $this->look();

        self::assertSame(['2026-12-21T09:00:00+00:00'], $this->recorded('failed_at'));
    }

    public function testAPullRequestTheForgeNoLongerFindsIsLoggedAndTheTickGoesOn(): void
    {
        $this->failures = [];
        $this->openHeadsFailedAt = ChangeNotFound::named(new ChangeId('7'));

        $this->look();

        self::assertSame([], $this->ledger->payloads());
        self::assertInstanceOf(ChangeNotFound::class, $this->logger->logged[0][1]['exception'] ?? null);
    }

    public function testAnAnsweredFailureIsNotAuditedAgainAndALaterFailureOfTheSameMainIs(): void
    {
        $this->composerAnswers(self::NOTHING, 0);
        $this->look();
        $this->composerAnswers(self::FOUND, 1);
        $this->nextLook();
        self::assertSame(['no_advisories'], $this->recorded('state'));

        $this->failures = [$this->failure(new DateTimeImmutable('2026-12-21T09:00:01Z'))];
        $this->nextLook();

        self::assertSame(['no_advisories', 'advisories'], $this->recorded('state'));
    }

    public function testAnUnknownAuditIsWrittenOnceAndTriedAgainOnlyAfterTheWait(): void
    {
        $this->composer('exit 100');
        $this->look();
        $this->nextLook();
        $this->composerAnswers(self::FOUND, 1);
        $this->clock->sleep(MainLooks::SECONDS - 1);
        $this->look();
        self::assertSame(['unknown'], $this->recorded('state'));

        $this->clock->sleep(1);
        $this->look();

        self::assertSame(['unknown', 'advisories'], $this->recorded('state'));
    }

    // Forced in the order that would audit twice without the lock: the other tick holds it when this one starts.
    public function testATickThatFindsTheLockHeldStartsNoSecondAudit(): void
    {
        $this->composerAnswers(self::FOUND, 1);
        $held = $this->locks->createLock('main-audit-'.hash('sha256', 'alpha'));
        self::assertTrue($held->acquire(false));

        $this->look();
        self::assertSame([], $this->ledger->payloads());
        $held->release();
        $this->look();

        self::assertCount(1, $this->ledger->payloads());
    }

    public function testComposerGetsAnEmptyHomeAndNoVariableOfThisInstall(): void
    {
        $this->composer('env > "$(dirname "$0")/env"; echo \''.self::NOTHING.'\'');
        putenv('INTAKT_AUDIT_TEST=held by the install');

        try {
            $this->look();
        } finally {
            putenv('INTAKT_AUDIT_TEST');
        }

        $environment = (string) file_get_contents($this->folder.'/env');
        self::assertStringNotContainsString('held by the install', $environment);
        self::assertMatchesRegularExpression('#^COMPOSER_HOME=.*/intakt-main-audit-[0-9a-f]+/\w+$#m', $environment);
    }

    public function testARefusedLedgerWriteIsLoggedAndTheTickGoesOn(): void
    {
        $this->composerAnswers(self::FOUND, 1);
        $this->ledger = new InMemoryLedger(0);

        $this->look();

        self::assertInstanceOf(MainAuditNotRecorded::class, $this->logger->logged[0][1]['exception'] ?? null);
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-audit-main-test-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder);
        $this->path = (string) getenv('PATH');
        $this->searchProgramsIn($this->folder.':/usr/bin:/bin');
        $this->filesystem = new Filesystem();
        $this->ledger = new InMemoryLedger();
        $this->clock = new MockClock('2026-12-21T09:05:00Z');
        $this->logger = new RecordingLogger();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->looks = new ArrayAdapter(clock: $this->clock);
        $this->main = new CommitId(str_repeat('a', 40));
        $this->failures = [$this->failure(new DateTimeImmutable('2026-12-21T09:00:00Z')), $this->failure(new DateTimeImmutable('2026-12-21T08:00:00Z'))];
    }

    protected function tearDown(): void
    {
        $this->searchProgramsIn($this->path);
        new Filesystem()->remove($this->folder);
    }

    private function searchProgramsIn(string $path): void
    {
        putenv('PATH='.$path);
        // Because Symfony Process gives a child $_ENV ahead of the process environment, so a search there could find the machine's Composer.
        if (array_key_exists('PATH', $_ENV)) {
            $_ENV['PATH'] = $path;
        }
    }

    private function composerAnswers(string $report, int $exitCode): void
    {
        $this->composer('cp composer.lock "$(dirname "$0")/composer.lock"; echo \''.$report.'\'; exit '.$exitCode);
    }

    private function composer(string $script): void
    {
        new Filesystem()->dumpFile($this->folder.'/composer', "#!/bin/sh\n".$script."\n");
        new Filesystem()->chmod($this->folder.'/composer', 0o755);
    }

    private function look(): void
    {
        $branches = self::createStub(ForgeBranches::class);
        $branches->method('branches')->willReturn([new ForgeBranch('feature', new CommitId(str_repeat('c', 40)), false, false, false), new ForgeBranch('main', $this->main, true, true, false)]);
        $elsewhere = self::createStub(ProjectForgeBranches::class);
        $elsewhere->method('of')->willReturn(null);
        $forge = self::createStub(ProjectForgeBranches::class);
        $forge->method('of')->willReturn($branches);
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('failedGatesOnBranch')->willReturn($this->failures);
        $openHeads = self::createStub(UntouchedAuditFailures::class);
        $openHeads->method('latestOn')->willReturnCallback(fn (): ?DateTimeImmutable => $this->openHeadsFailedAt instanceof ChangeNotFound ? throw $this->openHeadsFailedAt : $this->openHeadsFailedAt);
        $files = self::createStub(FilesAtCommit::class);
        $files->method('fileAt')->willReturnCallback(function (string $project, CommitId $commit, string $path): ?FileContent {
            if ($this->forgeRefusesFiles) {
                throw new ForgeReadFailed('GitHub answered 502 to a read.');
            }

            return $commit->equals($this->main) && isset($this->files[$path]) ? new FileContent($path, $commit, $this->files[$path]) : null;
        });

        $records = new MainAuditRecords($this->ledger);
        $blockers = $this->blockers();
        // Without a standing alert, because this ledger answers no read of several kinds; AdvisoryAlertsOfMainTest and AuditMainOnSqliteTest cover them.
        $alerts = new AdvisoryAlertsOfMain(new LedgerAdvisoryAlerts($this->ledger, new WatchedRepositories([]), $this->logger), $blockers, self::createStub(Notices::class), $this->logger, new EventDispatcher());
        $blocker = new FileAdvisoryBlocker($records, new FiledAdvisoryBlockers($this->ledger), $blockers, $alerts, $this->logger);

        new AuditMain(new MainLooks($this->looks, $this->clock, $this->logger), new AuditFailureOnMain([$elsewhere, $forge], $evidence, $openHeads), new TrustedAudit($files, new ComposerAudit($this->filesystem, $this->logger, $this->auditSeconds)), $records, $blocker, $alerts, $this->locks, $this->logger)->auditWhereItsCiFails('alpha');
    }

    private function blockers(): AdvisoryBlockers
    {
        if ($this->tracker instanceof ScriptedIssueTracker) {
            return new GitHubAdvisoryBlockers(new MarkedIssues($this->tracker->calls(), new GitHubMoments(), ScriptedIssueTracker::own(), $this->logger), new WatchedRepositories(['alpha' => ['github' => 'acme/widget']]));
        }

        $refusing = self::createStub(AdvisoryBlockers::class);
        $refusing->method('fileOnce')->willThrowException(new ForgeWriteFailed('GitHub answered 403 to a write.'));

        return $refusing;
    }

    private function failure(DateTimeImmutable $at): FailedCiGate
    {
        return new FailedCiGate('audit', $this->main, new CiRunOrigin('1', 'push', null), $at);
    }

    private function nextLook(): void
    {
        $this->clock->sleep(MainLooks::SECONDS);
        $this->look();
    }

    /**
     * @return list<mixed>
     */
    private function recorded(string $field): array
    {
        return array_column($this->ledger->payloads(), $field);
    }
}
