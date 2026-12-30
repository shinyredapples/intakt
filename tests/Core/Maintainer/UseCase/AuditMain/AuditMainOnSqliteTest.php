<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\AuditMain;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Domain\WaitingItem;
use Intakt\Core\Dashboard\Infrastructure\LiveWaitingPage;
use Intakt\Core\Dashboard\Infrastructure\MercureLiveUpdates;
use Intakt\Core\Dashboard\Infrastructure\WaitingPageReading;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\BuildStarts;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\HeadsInFlightCheck;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\RolledBackClaim;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\FindUntouchedGateFailures;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use Intakt\Core\Maintainer\Infrastructure\ComposerAudit;
use Intakt\Core\Maintainer\Infrastructure\LedgerAdvisoryAlerts;
use Intakt\Core\Maintainer\UseCase\AuditMain\AdvisoryAlertsOfMain;
use Intakt\Core\Maintainer\UseCase\AuditMain\AuditFailureOnMain;
use Intakt\Core\Maintainer\UseCase\AuditMain\AuditMain;
use Intakt\Core\Maintainer\UseCase\AuditMain\MainAuditRecords;
use Intakt\Core\Maintainer\UseCase\AuditMain\MainLooks;
use Intakt\Core\Maintainer\UseCase\AuditMain\TrustedAudit;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequestsHandler;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiGateEvidence;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubGateSteps;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForgeBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubProjectBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubWatchReads;
use Intakt\Plugin\GitHubForge\Infrastructure\RateLimitReadings;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\HomeAssistantNotifier\Infrastructure\HomeAssistantNotifier;
use Intakt\Plugin\Notifier\Infrastructure\LedgerNotices;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Dashboard\Infrastructure\PublishedLiveEvents;
use Intakt\Tests\Core\Lanes\UnknownExpiringRoom;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\NoHolds;
use Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot\QueuedBuilds;
use Intakt\Tests\Core\Watcher\RecordedPullRequests;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use Intakt\Tests\Plugin\GitHubForge\RecordedTrust;
use Intakt\Tests\Plugin\Notifier\ScriptedNotifier;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// The watcher's tick as the SQLite test install wires it, with GitHub scripted and Composer a script of its name, so the way from main's red CI, or from two red heads beside its green CI, to the ledger is proven through the container without reaching either.
#[CoversClass(AuditMain::class)]
#[CoversClass(AuditFailureOnMain::class)]
#[CoversClass(TrustedAudit::class)]
#[CoversClass(MainLooks::class)]
#[CoversClass(MainAuditRecords::class)]
#[CoversClass(ComposerAudit::class)]
#[CoversClass(WatchPullRequestsHandler::class)]
#[CoversClass(FindUntouchedGateFailures::class)]
#[CoversClass(AdvisoryAlertsOfMain::class)]
#[CoversClass(LedgerAdvisoryAlerts::class)]
#[UsesClass(AdvisoryAlert::class)]
#[UsesClass(LedgerNotices::class)]
#[UsesClass(LiveWaitingPage::class)]
#[UsesClass(MercureLiveUpdates::class)]
#[UsesClass(LiveEvent::class)]
#[UsesClass(WaitingPageReading::class)]
#[UsesClass(WaitingItem::class)]
#[UsesClass(GitHubForge::class)]
#[UsesClass(GitHubCiGateEvidence::class)]
#[UsesClass(GitHubGateSteps::class)]
#[UsesClass(GitHubProjectBranches::class)]
#[UsesClass(GitHubForgeBranches::class)]
#[UsesClass(GitHubJobLogs::class)]
#[UsesClass(GitHubWatchReads::class)]
#[UsesClass(RateLimitReadings::class)]
#[UsesClass(FindChangedPullRequests::class)]
#[UsesClass(SeenListings::class)]
final class AuditMainOnSqliteTest extends KernelTestCase
{
    private const array SETTINGS = [
        'GITHUB_APP_ID' => '12345',
        'GITHUB_APP_INSTALLATION_ID' => '678',
        'GITHUB_APP_PERMISSIONS' => 'contents:write,issues:write,pull_requests:write,workflows:write',
        'GITHUB_APP_REPOSITORIES' => 'acme/widget,acme/gadget',
    ];

    private const string PRIVATE_KEY = 'GITHUB_APP_PRIVATE_KEY';
    private const string MAIN_HEAD = '5495aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OLDER_MAIN = '5494eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const string COULD_NOT_RUN = 'CI fails the audit on what main of widget locks, but Intakt\'s audit of '.self::MAIN_HEAD.' could not run, so its state is unknown: no_valid_report';
    private const string ID_IN_THE_LOG = 'GHSA-0000-0000-0000';
    private const string REPORT = '{"advisories":{"twig/twig":[{"advisoryId":"PKSA-aaaa"},{"advisoryId":"PKSA-bbbb"}]},"abandoned":[]}';
    private const string LOCK = '{"packages":[{"name":"twig/twig","version":"3.0.0"}]}';
    private const string LOG_ADDRESS = 'https://logs.example.test/job/9802';
    private const string PUSHED = 'Main of widget has security advisories, and no build starts by itself. Blocker #1 waits for a repair: https://github.com/acme/widget/issues/1';
    private const array CARD = ['Advisory blocker #1 of widget waits for a repair', 'https://github.com/acme/widget/issues/1'];
    private const string FIXTURES = __DIR__.'/../../../../Plugin/GitHubForge/Fixtures/';

    private string $folder;

    private string $path;

    /** @var array<mixed> */
    private array $savedServer;

    /** @var array<mixed> */
    private array $savedEnv;

    private bool $logWasRead = false;

    private ?RecordedTrust $trust = null;

    // Kept across ticks, because GitHub keeps them too.
    /** @var list<array<mixed>> */
    private array $issues = [];

    private bool $mainIsGreen = false;

    private string $auditFailedAt = '2026-12-11T09:09:00Z';

    private ScriptedNotifier $phone;

    private PublishedLiveEvents $published;

    // The recording above unless a test puts a hub that is down in its place.
    private LiveUpdates $live;

    // By range; any other range lists a source file, because a head holds the inputs as main does unless a test says otherwise.
    /** @var array<string, string> */
    private array $changed = [];

    /** @var list<string> */
    private array $compared = [];

    /** @var array<int, string> */
    private array $testedBases = [];

    private int $listings = 0;

    private ?Closure $firstListingTakes = null;

    // No build step is in this install's ledger, so it stands for one that only reviews; the second tick starts on an empty ledger, so only the forge can tell that the issue stands.
    public function testATickFilesOneBlockerIssueNamedForThePackagesAndASecondDetectionFilesNothingMore(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');

        $this->tick();
        $this->tick();

        self::assertSame([['Update twig/twig: security advisories on main', ['blocker']]], array_map(static fn (array $issue): array => [$issue['title'] ?? null, $issue['labels'] ?? null], $this->issues));
        self::assertCount(1, iterator_to_array(self::getContainer()->get(Ledger::class)->readOfKind(LedgerEventKind::AdvisoryBlockerFiled), false));
    }

    // The limit's own log line proves the free slot was offered the filed issue, so the empty claims are the limit's doing.
    public function testATickOfAProjectAtItsOpenPullRequestLimitFilesTheIssueRaisesTheAlertAndNoBuildStarts(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');

        $this->tick();
        [$builds, $logger] = $this->fillAFreeSlotOfAProjectAtItsLimit();

        self::assertCount(1, $this->issues);
        self::assertSame([[['widget', 1]], [self::PUSHED]], [$this->alerts(), array_column($this->phone->pushed, 'message')]);
        self::assertSame([self::CARD], $this->cards());
        self::assertSame([], $builds->messages);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM build_start'));
        self::assertSame(['No new task of project {project} starts: {open} open pull requests reach its limit of {limit}.'], array_column($logger->cleanLogs(), 1));
    }

    // The other half, that the fix is not marked from its text, is BlockerMarkingOnSqliteTest's, because marking is the review lane's.
    public function testAnInstallThatOnlyReviewsFilesTheIssueAndRaisesTheAlert(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');

        $this->tick();

        $ledger = self::getContainer()->get(Ledger::class);
        self::assertSame([], iterator_to_array($ledger->readOfKind(LedgerEventKind::BuildStepEnded), false), 'No build of this install ran.');
        self::assertSame([[['widget', 1]], [self::PUSHED]], [$this->alerts(), array_column($this->phone->pushed, 'message')]);
        self::assertSame([self::CARD], $this->cards());
    }

    // On one kept ledger and with a later failure, so the second look audits again and only the records keep it from another issue or notice.
    public function testTwoUnchangedHeadsRaiseOneAlertAndASecondDetectionOnTheSameLedgerAddsNothing(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->mainIsGreenAndTheAuditFailsOn(5406, 5413);
        $this->tick();
        self::assertSame([[['widget', 1]], [self::PUSHED]], [$this->alerts(), array_column($this->phone->pushed, 'message')]);

        $this->auditFailedAt = '2026-12-11T09:19:00Z';
        $this->nextLook();

        self::assertCount(2, $this->recorded());
        self::assertSame([1, [['widget', 1]], 1], [count($this->issues), $this->alerts(), count($this->phone->pushed)]);
        self::assertSame([self::CARD], $this->cards());
    }

    public function testAClosedIssueEndsItsAlertAlsoOnceMainAndEveryHeadAreGreenAgain(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->tick();
        self::assertSame([1, [self::CARD]], [count($this->alerts()), $this->cards()]);

        $this->issues[0]['state'] = 'closed';
        $this->mainIsGreen = true;
        $this->nextLook();

        self::assertSame([[], [], 1], [$this->alerts(), $this->cards(), count($this->phone->pushed)]);
    }

    public function testTwoUnchangedHeadsPublishTheOpenPageWithOneCardAndASecondDetectionAddsNoSecondItem(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->mainIsGreenAndTheAuditFailsOn(5406, 5413);
        $this->tick();
        self::assertSame([[self::CARD[0]]], $this->publishedCards());

        $this->auditFailedAt = '2026-12-11T09:19:00Z';
        $this->nextLook();

        self::assertCount(2, $this->recorded());
        self::assertSame([[self::CARD[0]], [self::CARD[0]]], $this->publishedCards());
    }

    public function testAClosedIssuePublishesTheOpenPageWithoutItsCard(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->tick();

        $this->issues[0]['state'] = 'closed';
        $this->mainIsGreen = true;
        $this->nextLook();

        self::assertSame([[self::CARD[0]], []], $this->publishedCards());
    }

    public function testALookThatChangesNoAlertPublishesNothing(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->tick();

        $this->mainIsGreen = true;
        $this->nextLook();

        self::assertSame([[self::CARD[0]]], $this->publishedCards());
    }

    public function testAHubThatIsDownLeavesTheIssueTheAlertAndTheNoticeOfTheTickInPlace(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $log = new BufferingLogger();
        $this->live = new MercureLiveUpdates(new MockHub('http://localhost/.well-known/mercure', new StaticTokenProvider('token'), static fn (): string => throw new RuntimeException('Connection refused')), $log);

        $this->tick();

        self::assertContains(DashboardTopics::WAITING, array_column(array_column($log->cleanLogs(), 2), 'topic'));
        self::assertSame([1, [['widget', 1]], [self::PUSHED]], [count($this->issues), $this->alerts(), array_column($this->phone->pushed, 'message')]);
    }

    public function testATickWhoseAuditCannotRunFilesNoIssueAndRaisesNoAlert(): void
    {
        $this->composer('echo "curl error 7" >&2; exit 100');

        $this->tick();

        self::assertSame([[], [], []], [$this->issues, $this->alerts(), $this->phone->pushed]);
        self::assertLoggedError('warning', self::COULD_NOT_RUN);
    }

    // The second tick starts on an empty ledger, so its own audit found the advisories again and only the forge can tell that the issue stands.
    public function testTwoUnchangedHeadsFailingTheAuditWhileMainsCiIsGreenFileOneIssueAndASecondDetectionFilesNothingMore(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->mainIsGreenAndTheAuditFailsOn(5406, 5413);

        $this->tick();
        self::assertSame(['Update twig/twig: security advisories on main'], array_column($this->issues, 'title'));
        $this->tick();

        self::assertCount(1, $this->issues);
        self::assertSame([[self::MAIN_HEAD, '2026-12-11T09:09:00+00:00', 'advisories']], array_map(static fn (mixed $line): array => is_array($line) ? [$line['main'] ?? null, $line['failed_at'] ?? null, $line['state'] ?? null] : [], $this->recorded()));
    }

    public function testOneUnchangedHeadFailingTheAuditAloneStartsNoAuditAndFilesNothing(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->mainIsGreenAndTheAuditFailsOn(5406);

        $this->tick();

        self::assertTrue($this->logWasRead, 'The one head\'s failure is read.');
        self::assertSame([[], []], [$this->recorded(), $this->issues]);
    }

    public function testAHeadThatChangesTheLockFileIsNoSecondHeadAndFilesNothing(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->mainIsGreenAndTheAuditFailsOn(5406, 5413);
        $this->changed[self::MAIN_HEAD.'...'.self::headOf(5413)] = 'composer.lock';

        $this->tick();

        self::assertTrue($this->logWasRead, 'The other head\'s failure is read.');
        self::assertSame([[], []], [$this->recorded(), $this->issues]);
    }

    public function testAHeadTestedOnABaseWithAnotherLockFileIsNoSecondHeadAndFilesNothing(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->mainIsGreenAndTheAuditFailsOn(5406, 5413);
        $this->testedBases[5413] = self::OLDER_MAIN;
        $this->changed[self::OLDER_MAIN.'...'.self::MAIN_HEAD] = 'composer.lock';

        $this->tick();

        self::assertContains(self::OLDER_MAIN.'...'.self::MAIN_HEAD, $this->compared);
        self::assertSame([[], []], [$this->recorded(), $this->issues]);
    }

    public function testTwoUnchangedHeadsWhoseTrustedAuditCannotRunLeaveMainUnknownAndFileNothing(): void
    {
        $this->composer('echo "curl error 7" >&2; exit 100');
        $this->mainIsGreenAndTheAuditFailsOn(5406, 5413);

        $this->tick();

        self::assertSame(['unknown'], array_column($this->recorded(), 'state'));
        self::assertSame([], $this->issues);
        self::assertLoggedError('warning', self::COULD_NOT_RUN);
    }

    // A forced slow head step: the heads' listing takes more than half a tick, so the reserve would admit another listing again, and one for the audit would cost the next tick's heads theirs.
    public function testBelowTheForgesReserveASlowTickReadsNoHeadForTheAuditAndTheNextTickListsTheHeadsAgain(): void
    {
        $this->composer('echo \''.self::REPORT.'\'; exit 1');
        $this->mainIsGreenAndTheAuditFailsOn(5406, 5413);
        $this->install();
        $container = self::getContainer();
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        // At the real moment, because the cache that keeps GitHub's budget expires a past reset on system time.
        $clock->pinAt($clock->now()->format('c'));
        $this->firstListingTakes = static fn () => $clock->sleep(35);
        $container->get(RateLimitReadings::class)->observe('678', 200, ['x-ratelimit-limit' => ['5000'], 'x-ratelimit-remaining' => ['999'], 'x-ratelimit-reset' => [(string) $clock->now()->modify('+30 minutes')->getTimestamp()]]);
        $container->set(FindChangedPullRequests::class, new FindChangedPullRequests($container->get(GitHubWatchReads::class), $container->get(SeenListings::class), new NullLogger()));
        $handler = $container->get(WatchPullRequestsHandler::class);

        $handler(new WatchPullRequests('widget'));
        $inTheSlowTick = $this->listings;
        $clock->sleep(25);
        $handler(new WatchPullRequests('widget'));

        self::assertSame([1, 2], [$inTheSlowTick, $this->listings]);
        self::assertSame([[], [], []], [$this->compared, $this->recorded(), $this->issues]);
    }

    public function testATickRecordsTheAdvisoriesOfIntaktsOwnAuditAndNotTheIdInMainsCiLog(): void
    {
        $this->composer('cp composer.lock "$(dirname "$0")/audited.lock"; echo \''.self::REPORT.'\'; exit 1');

        $this->tick();

        self::assertStringContainsString(self::ID_IN_THE_LOG, $this->ciLog());
        self::assertTrue($this->logWasRead, 'The tick reads the log that names the other advisory.');
        self::assertSame(self::LOCK, file_get_contents($this->folder.'/audited.lock'));
        self::assertSame([[
            'project' => 'widget',
            'main' => self::MAIN_HEAD,
            'failed_at' => '2026-12-11T09:09:00+00:00',
            'state' => 'advisories',
            'advisories' => [['id' => 'PKSA-aaaa', 'package' => 'twig/twig'], ['id' => 'PKSA-bbbb', 'package' => 'twig/twig']],
            'cause' => null,
        ]], $this->recorded());
    }

    public function testATickWhoseAuditCannotRunRecordsMainAsUnknownWithoutAnAdvisory(): void
    {
        $this->composer('echo "curl error 7" >&2; exit 100');

        $this->tick();

        self::assertTrue($this->logWasRead, 'The log names an advisory, which must not stand in for the missing audit.');
        self::assertSame([[
            'project' => 'widget',
            'main' => self::MAIN_HEAD,
            'failed_at' => '2026-12-11T09:09:00+00:00',
            'state' => 'unknown',
            'advisories' => [],
            'cause' => 'no_valid_report',
        ]], $this->recorded());
        self::assertLoggedError('warning', self::COULD_NOT_RUN);
    }

    protected function setUp(): void
    {
        $this->phone = new ScriptedNotifier();
        $this->live = $this->published = new PublishedLiveEvents();
        $this->folder = sys_get_temp_dir().'/intakt-audit-main-on-sqlite-'.bin2hex(random_bytes(6));
        new Filesystem()->dumpFile($this->folder.'/recording.json', '{"pulls":[],"workflow_runs":[]}');
        $this->path = (string) getenv('PATH');
        $this->savedServer = $_SERVER;
        $this->savedEnv = $_ENV;
        foreach ([...self::SETTINGS, self::PRIVATE_KEY => AppKey::generate()->private] as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
        putenv('PATH='.$this->folder.':/usr/bin:/bin');
        // Because Symfony Process gives a child $_ENV ahead of the process environment, so a search there could find the machine's Composer.
        $_ENV['PATH'] = $this->folder.':/usr/bin:/bin';
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->path);
        $_SERVER = $this->savedServer;
        $_ENV = $this->savedEnv;
        new Filesystem()->remove($this->folder);
        parent::tearDown();
    }

    private function composer(string $script): void
    {
        new Filesystem()->dumpFile($this->folder.'/composer', "#!/bin/sh\n".$script."\n");
        new Filesystem()->chmod($this->folder.'/composer', 0o755);
    }

    // In one recording, because the test container lists the heads from it and the scripted GitHub answers the audit's listing with its pull requests.
    private function mainIsGreenAndTheAuditFailsOn(int ...$numbers): void
    {
        $this->mainIsGreen = true;
        new Filesystem()->dumpFile($this->folder.'/recording.json', json_encode([
            'pulls' => array_map(static fn (int $number): array => ['number' => $number, 'html_url' => 'https://github.com/acme/widget/pull/'.$number, 'title' => 'feat: change '.$number, 'head' => ['sha' => self::headOf($number)], 'updated_at' => '2026-12-11T09:00:00Z'], array_values($numbers)),
            'workflow_runs' => array_map(static fn (int $number): array => ['name' => 'ci', 'event' => 'pull_request', 'created_at' => '2026-12-11T09:00:00Z', 'head_sha' => self::headOf($number), 'status' => 'completed', 'conclusion' => 'failure'], array_values($numbers)),
        ], JSON_THROW_ON_ERROR));
    }

    private static function headOf(int $number): string
    {
        return str_pad((string) $number, 40, 'c');
    }

    private function tick(): void
    {
        $this->install();

        self::getContainer()->get(WatchPullRequestsHandler::class)(new WatchPullRequests('widget'));
    }

    private function install(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $recorded = new RecordedPullRequests($this->folder.'/recording.json');
        $container->set(RecordedPullRequests::class, $recorded);
        // Before anything else is read, because a service the container already made cannot be replaced.
        $container->set(WatchedProjects::class, new WatchedProjects(['widget' => ['repository' => $this->folder, 'base' => 'main', 'task' => 'Review the change against its title.', 'github' => 'acme/widget']], $recorded, $recorded));
        $container->set(HomeAssistantNotifier::class, $this->phone);
        $container->set(LiveUpdates::class, $this->live);
        EmptyDatabase::rowsIn($container);
        $this->trust = new RecordedTrust($container->get(ClockInterface::class));
        $github = new MockHttpClient($this->github(...), 'https://api.github.com');
        $container->set('http_client', $github);
        $container->set('github.client', $github);
        $container->set(WatchedRepositories::class, new WatchedRepositories(['widget' => ['github' => 'acme/widget']]));
        $container->set(GitHubJobLogs::class, new GitHubJobLogs($container->get(GitHubCalls::class), $container->get(CheckedInstallationTokens::class), new MockHttpClient($this->download(...))));
    }

    // The filed issue is offered as the next new task, so only the limit of one open pull request can hold it.
    /**
     * @return array{QueuedBuilds, BufferingLogger}
     */
    private function fillAFreeSlotOfAProjectAtItsLimit(): array
    {
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $ledger = $container->get(Ledger::class);
        $slots = new BuildSlots($manager->getConnection());
        $logger = new BufferingLogger();
        $builds = new QueuedBuilds($manager->getConnection());
        $source = self::createStub(WorkSource::class);
        $source->method('queue')->willReturn(WorkQueue::listed([], []));
        $source->method('nextWork')->willReturn(WorkPick::picked(new Task(1, 'Update twig/twig', null, null)));
        $source->method('openPullRequestCount')->willReturn(1);
        $limit = new HeadsInFlightCheck($source, new LedgerOpenPullRequestCounts($ledger, $slots, $logger, ['widget' => 1], 1), $logger, new UnknownExpiringRoom(), $ledger, $slots);

        new FillBuildSlotHandler($source, $slots, new LaneTasks($manager), new BuildStarts($manager), $manager, $container->get('state_machine.lane_task'), 1, ['widget' => 100], $container->get(ClockInterface::class), new ReviewCapAdmission(new ReviewLaneHeads($manager), 2, $logger), $limit, $builds, new RolledBackClaim($container->get('doctrine')), NoHolds::forBuilds())(new FillBuildSlot('widget', 1));

        return [$builds, $logger];
    }

    /**
     * @return list<array{string, int}>
     */
    private function alerts(): array
    {
        return array_map(static fn (AdvisoryAlert $alert): array => [$alert->project, $alert->issue], self::getContainer()->get(LedgerAdvisoryAlerts::class)->standingOldestFirst());
    }

    // What Waiting on you lists, so the way from the filing to the owner's card is proven in one install.
    /**
     * @return list<array{string, ?string}>
     */
    private function cards(): array
    {
        return array_map(static fn (WaitingItem $item): array => [$item->lead, $item->link], self::getContainer()->get(WaitingPageReading::class)->read()->items);
    }

    // The leads of the cards in each update the Waiting on you topic got, because that is what an open page shows after it.
    /**
     * @return list<list<string>>
     */
    private function publishedCards(): array
    {
        $updates = array_filter($this->published->events, static fn (LiveEvent $event): bool => DashboardTopics::WAITING === $event->topic);

        return array_map(static fn (LiveEvent $event): array => new Crawler($event->turboStream)->filter('.wait-item h2')->each(static fn (Crawler $lead): string => $lead->text()), array_values($updates));
    }

    // In the install the last tick left, because a new one would start on an empty ledger; the clock passes the wait between two looks.
    private function nextLook(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt($clock->now()->modify('+'.(MainLooks::SECONDS + 1).' seconds')->format('c'));

        self::getContainer()->get(WatchPullRequestsHandler::class)(new WatchPullRequests('widget'));
    }

    /**
     * @param array<mixed> $options
     */
    private function github(string $method, string $url, array $options): ResponseInterface
    {
        // Escaped here, because the HTTP client sends the brackets of `[bot]` as they are, which GitHub accepts and RFC 3986 does not.
        $address = new Uri(strtr($url, ['[' => '%5B', ']' => '%5D']));
        $path = $address->getPath();

        return match (true) {
            '/app/installations/678' === $path => new MockResponse((string) file_get_contents(self::FIXTURES.'installation_issues_write.json')),
            '/repos/acme/widget' === $path => new MockResponse('{"default_branch":"main"}'),
            '/repos/acme/widget/branches' === $path => $this->json([['name' => 'main', 'commit' => ['sha' => self::MAIN_HEAD], 'protected' => true]]),
            '/repos/acme/widget/pulls' === $path => $this->listed(),
            '/repos/acme/widget/actions/runs' === $path => $this->json(['total_count' => 1, 'workflow_runs' => [$this->runAt((string) $address->getQuery())]]),
            1 === preg_match('#^/repos/acme/widget/compare/([0-9a-f]{40}\.\.\.[0-9a-f]{40})$#', $path, $range) => $this->comparisonOf($range[1]),
            1 === preg_match('#^/repos/acme/widget/actions/runs/(\d+)/jobs$#', $path, $run) => $this->json(['total_count' => 1, 'jobs' => [$this->failedJob((int) $run[1])]]),
            1 === preg_match('#^/repos/acme/widget/commits/[0-9a-f]{40}/check-suites$#', $path) => new MockResponse('{"total_count":0,"check_suites":[]}'),
            1 === preg_match('#^/repos/acme/widget/actions/jobs/\d+/logs$#', $path) => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => self::LOG_ADDRESS]]),
            'GET /repos/acme/widget/issues' === $method.' '.$path => $this->json($this->issues),
            'POST /repos/acme/widget/issues' === $method.' '.$path => $this->json($this->issues[] = [...(array) json_decode(is_string($options['body'] ?? null) ? $options['body'] : '', true, flags: JSON_THROW_ON_ERROR), 'number' => count($this->issues) + 1, 'state' => 'open', 'user' => ['login' => RecordedTrust::OWN_IDENTITY, 'type' => 'Bot'], 'performed_via_github_app' => null]),
            1 === preg_match('#^GET /repos/acme/widget/issues/(\d+)$#', $method.' '.$path, $issue) => $this->json($this->issues[(int) $issue[1] - 1]),
            str_starts_with($path, '/repos/acme/widget/contents/') => $this->fileOfMain($path, (string) $address->getQuery()),
            default => ($this->trust ?? throw new LogicException('No trust was scripted.'))->answer($url, $options),
        };
    }

    /**
     * @param array<mixed> $answer
     */
    private function json(array $answer): MockResponse
    {
        return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR));
    }

    private function listed(): MockResponse
    {
        if (1 === ++$this->listings) {
            $this->firstListingTakes?->__invoke();
        }

        $recording = json_decode((string) file_get_contents($this->folder.'/recording.json'), true, flags: JSON_THROW_ON_ERROR);

        return $this->json(is_array($recording) && is_array($recording['pulls'] ?? null) ? $recording['pulls'] : throw new LogicException('The recording lists no pull requests.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function runAt(string $query): array
    {
        parse_str($query, $asked);
        if (self::MAIN_HEAD === ($asked['head_sha'] ?? null)) {
            return [...$this->failedPushRun(), 'conclusion' => $this->mainIsGreen ? 'success' : 'failure'];
        }

        $head = is_string($asked['head_sha'] ?? null) ? $asked['head_sha'] : throw new LogicException('Runs asked without a head: '.$query);
        $number = (int) $head;

        return [...$this->failedPushRun(), 'id' => $number, 'event' => 'pull_request', 'head_branch' => 'feat/'.$number, 'head_sha' => $head, 'pull_requests' => [['number' => $number, 'base' => ['ref' => 'main', 'sha' => $this->testedBases[$number] ?? self::MAIN_HEAD]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function failedPushRun(): array
    {
        return [
            'id' => 802,
            'workflow_id' => 10,
            'run_number' => 2,
            'run_attempt' => 1,
            'event' => 'push',
            'head_branch' => 'main',
            'head_sha' => self::MAIN_HEAD,
            'status' => 'completed',
            'conclusion' => 'failure',
            'created_at' => '2026-12-11T09:00:00Z',
            'pull_requests' => [],
            'path' => '.github/workflows/ci.yml',
        ];
    }

    private function comparisonOf(string $range): MockResponse
    {
        $this->compared[] = $range;

        return $this->json(['status' => 'diverged', 'files' => [['filename' => $this->changed[$range] ?? 'src/Board.php', 'status' => 'modified']]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function failedJob(int $run): array
    {
        $gateStep = ['name' => 'Run the gates', 'number' => 12, 'status' => 'completed', 'conclusion' => 'failure', 'started_at' => '2026-12-11T08:59:00Z', 'completed_at' => $this->auditFailedAt];

        return ['id' => $run + 9000, 'run_id' => $run, 'run_attempt' => 1, 'name' => 'check', 'status' => 'completed', 'conclusion' => 'failure', 'steps' => [$gateStep]];
    }

    // Answered only at main's head, so an audit of any other commit's files fails the test.
    private function fileOfMain(string $path, string $query): MockResponse
    {
        return match ([$path, $query]) {
            ['/repos/acme/widget/contents/composer.json', 'ref='.self::MAIN_HEAD] => new MockResponse('{"name":"acme/widget"}'),
            ['/repos/acme/widget/contents/composer.lock', 'ref='.self::MAIN_HEAD] => new MockResponse(self::LOCK),
            default => throw new LogicException('No scripted file for '.$path.'?'.$query),
        };
    }

    private function download(string $method, string $url): MockResponse
    {
        $this->logWasRead = $this->logWasRead || self::LOG_ADDRESS === $url;

        return new MockResponse($this->ciLog());
    }

    private function ciLog(): string
    {
        return (string) file_get_contents(self::FIXTURES.'gate_evidence/audit_failed.log');
    }

    /**
     * @return list<mixed>
     */
    private function recorded(): array
    {
        $rows = self::getContainer()->get(Ledger::class)->readOfKind(LedgerEventKind::MainAudited);

        return array_map(static fn ($row): mixed => json_decode($row->event->payload, true, flags: JSON_THROW_ON_ERROR), iterator_to_array($rows, false));
    }
}
