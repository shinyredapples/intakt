<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\ProjectNames;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Domain\GreenHeadWait;
use Intakt\Core\Dashboard\Domain\OverdueHead;
use Intakt\Core\Dashboard\Infrastructure\MercureLiveUpdates;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Intakt\Core\Dashboard\Infrastructure\ProjectCardsRoundUpdates;
use Intakt\Core\Dashboard\UseCase\ShowStatus\OverdueGreenHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\VerdictPublished;
use Intakt\Core\Review\Domain\ChangeRound;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Infrastructure\HeadCiObservations;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Dashboard\Infrastructure\PublishedLiveEvents;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Support\DiffRead;
use Intakt\Tests\Support\PinnableClock;
use Intakt\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Uid\Uuid;

// Through the kernel, the database and the Doctrine ledger, because the two views must agree on the same stored heads and each builds its own board to find their rounds.
#[Group('persistence')]
#[CoversClass(ProjectCards::class)]
#[CoversClass(OverdueHead::class)]
#[CoversClass(ProjectCardsRoundUpdates::class)]
#[UsesClass(OverdueGreenHeads::class)]
#[UsesClass(GreenHeadWait::class)]
#[UsesClass(HeadCiObservations::class)]
final class OverdueHeadsOnProjectCardsTest extends WebTestCase
{
    private const string GREEN_AT = '2026-11-02T10:00:00+00:00';
    private const string PULL_REQUEST = 'https://github.com/acme/widgets/pull/7';
    private const string OTHER_PULL_REQUEST = 'https://github.com/acme/widgets/pull/6';

    private KernelBrowser $browser;
    private PinnableClock $clock;
    private EntityManagerInterface $entities;
    private PublishedLiveEvents $pushed;

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function stages(): iterable
    {
        yield 'no round started' => [[], 'waiting_to_start'];
        yield 'a round the ledger has not started' => [['stored'], 'queued'];
        yield 'reviewers working' => [['stored', 'started'], 'in_review'];
        yield 'judged and never published' => [['stored', 'started', 'judged'], 'not_published'];
        yield 'no outcome in time' => [['stored', 'started', 'two days later'], 'ended_without_verdict'];
    }

    /**
     * @param list<string> $stages
     */
    #[DataProvider('stages')]
    public function testTheProjectCardShowsTheSameOverdueHeadAndWaitReasonAsTheStatus(array $stages, string $reason): void
    {
        $this->reach($stages, $this->greenHead('alpha', self::PULL_REQUEST));
        $this->clock->sleep(20 * 60);

        self::assertSame([['change' => self::PULL_REQUEST, 'head' => SampleIdentity::HEAD, 'green_since' => self::GREEN_AT, 'reason' => $reason]], $this->statusOf('alpha'));
        self::assertSame(['#7 at aaaaaaaaaaaa '.GreenHeadWait::from($reason)->plainWords()], $this->cardLinesOf('alpha'));
    }

    public function testAHeadWhoseChangeIsNoGitHubAddressIsNamedAsRecordedWithoutANumberSign(): void
    {
        $this->greenHead('alpha', 'feat/widgets');
        $this->clock->sleep(20 * 60);

        self::assertSame(['feat/widgets at aaaaaaaaaaaa waiting to start'], $this->cardLinesOf('alpha'));
    }

    public function testTheProjectsPageReadsNoDiffOfAStoredRoundOfAnOverdueHead(): void
    {
        $this->reach(['stored', 'started', 'judged'], $this->greenHead('alpha', self::PULL_REQUEST));
        $this->store(self::PULL_REQUEST, 2);
        $this->clock->sleep(20 * 60);
        // Forgotten, because the page must read the rounds from their table as a new process does.
        $this->entities->clear();

        $queries = $this->queriesOfTheProjectsPage();

        self::assertSame(['#7 at aaaaaaaaaaaa judged, verdict not published'], $this->linesOf($this->browser->getCrawler(), 'alpha'));
        self::assertNotSame([], array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'review_round')));
        self::assertSame([], array_values(array_filter($queries, DiffRead::isMadeBy(...))));
    }

    public function testAHeadOneSecondShortOfTwentyMinutesIsOnNeitherView(): void
    {
        $this->greenHead('alpha', self::PULL_REQUEST);
        $this->clock->sleep(20 * 60 - 1);

        self::assertSame([], $this->statusOf('alpha'));
        self::assertSame([], $this->cardLinesOf('alpha'));
    }

    public function testAPublishedVerdictClearsTheHeadFromTheStatusAndThePushedCard(): void
    {
        // A second head stays overdue, so only the published one can be what left both views.
        $this->greenHead('alpha', self::OTHER_PULL_REQUEST);
        $round = $this->reach(['stored', 'started', 'judged'], $this->greenHead('alpha', self::PULL_REQUEST));
        self::assertNotNull($round);
        $this->clock->sleep(20 * 60);
        self::assertSame([self::OTHER_PULL_REQUEST, self::PULL_REQUEST], array_column($this->statusOf('alpha'), 'change'));
        self::assertCount(2, $this->cardLinesOf('alpha'));

        $round->recordPublication($this->clock->now(), HeadStatus::Success, OwnerFindings::None);
        $this->entities->flush();
        $this->dispatcher()->dispatch(new VerdictPublished($round->id()->toRfc4122()));

        self::assertSame([self::OTHER_PULL_REQUEST], array_column($this->statusOf('alpha'), 'change'));
        self::assertSame(['#6 at aaaaaaaaaaaa waiting to start'], $this->cardLinesOf('alpha'));
        self::assertSame(['#6 at aaaaaaaaaaaa waiting to start'], $this->linesOf($this->pushedCards(), 'alpha'));
    }

    public function testAnOverdueHeadIsOnItsOwnProjectsCardOnly(): void
    {
        $this->greenHead('beta', 'https://github.com/acme/gadgets/pull/9');
        $this->clock->sleep(20 * 60);

        self::assertSame([], $this->cardLinesOf('alpha'));
        self::assertSame(['#9 at aaaaaaaaaaaa waiting to start'], $this->cardLinesOf('beta'));
    }

    protected function setUp(): void
    {
        $this->browser = self::createClient(server: ['HTTP_HOST' => 'localhost:7780']);
        // One kernel for the whole test, because a rebooted one would lose the pinned clock.
        $this->browser->disableReboot();
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $this->clock = $clock;
        $this->clock->pinAt(self::GREEN_AT);

        // Configured, so each has a card before its first review, as a watched project has.
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('projects')->willReturn(new ProjectNames('alpha', 'beta'));
        $tiers->method('resolve')->willReturn(new ResolvedModel(Provider::Anthropic, 'model-a'));
        self::getContainer()->set(TierResolver::class, $tiers);
        $this->pushed = new PublishedLiveEvents();
        self::getContainer()->set(MercureLiveUpdates::class, $this->pushed);

        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
    }

    // Handed to Intakt, because the test's projects have no mode, and a live project publishes only the verdicts of pull requests handed to it.
    private function greenHead(string $project, string $change): OpenChange
    {
        $this->append(LedgerEventKind::ChangeHandedToIntakt, ['project' => $project, 'change' => $change, 'head' => SampleIdentity::HEAD]);
        $open = new OpenChange(new ChangeId($change), new CommitId(SampleIdentity::HEAD), $this->clock->now());
        $this->entities->persist(new SeenChange($project, $change, $open));
        $this->entities->flush();
        new HeadCiObservations($this->entities, $this->clock)->observe($project, new HeadDecision($open, HeadAdmission::Green));

        return $open;
    }

    /**
     * @param list<string> $stages
     */
    private function reach(array $stages, OpenChange $open): ?ReviewRound
    {
        if ([] === $stages) {
            return null;
        }

        $change = $open->id->value;
        $round = $this->store($change, 1);
        $id = $round->id()->toRfc4122();
        $this->entities->persist(new StartedRound('alpha', $open, $id));
        $this->entities->flush();

        if (in_array('started', $stages, true)) {
            $this->append(LedgerEventKind::ReviewStarted, ['round' => $id, 'project' => 'alpha', 'reviewers' => 1, 'change' => $change, 'number' => 1]);
        }

        if (in_array('judged', $stages, true)) {
            $this->append(LedgerEventKind::JudgeDone, ['round' => $id, 'act' => [], 'follow_ups' => []]);
        }

        if (in_array('two days later', $stages, true)) {
            $this->clock->sleep(2 * 24 * 60 * 60);
        }

        return $round;
    }

    private function store(string $change, int $number): ReviewRound
    {
        $round = new ReviewRound(Uuid::v7(), new ReviewTarget(new ReviewSubject('alpha', __DIR__, 'Add the thing.', 'diff --git a/a b/a'), SampleIdentity::any()), new ChangeRound($change, $number, null));
        $this->entities->persist($round);
        $this->entities->flush();

        return $round;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function append(LedgerEventKind $kind, array $data): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        self::assertTrue($ledger->append(new LedgerEvent($kind, json_encode($data, JSON_THROW_ON_ERROR)))->succeeded());
    }

    /**
     * @return list<array<string, string>>
     */
    private function statusOf(string $project): array
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $command = new CommandTester(new Application($kernel)->find('intakt:status'));
        $command->execute(['--format' => 'json']);

        /** @var array{projects: list<array{name: string, overdue_green_heads: list<array<string, string>>}>} $status */
        $status = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        return array_column($status['projects'], 'overdue_green_heads', 'name')[$project] ?? [];
    }

    /**
     * @return list<string>
     */
    private function queriesOfTheProjectsPage(): array
    {
        // The kernel is not rebooted before the request, so without this the profile would also count the queries that wrote the rows.
        $profiler = self::getContainer()->get('profiler');
        self::assertInstanceOf(Profiler::class, $profiler);
        $profiler->reset();
        $this->browser->enableProfiler();
        $this->browser->request('GET', '/projects');
        self::assertResponseIsSuccessful();
        $profile = $this->browser->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $logged = $collector->getQueries()['default'] ?? [];
        self::assertIsArray($logged);

        return array_values(array_map(static fn (mixed $query): string => is_array($query) && is_string($query['sql'] ?? null) ? $query['sql'] : '', $logged));
    }

    /**
     * @return list<string>
     */
    private function cardLinesOf(string $project): array
    {
        $page = $this->browser->request('GET', '/projects');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter(sprintf('[data-project="%s"]', $project)));

        return $this->linesOf($page, $project);
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    private function pushedCards(): Crawler
    {
        $cards = array_last(array_filter($this->pushed->events, static fn (LiveEvent $event): bool => DashboardTopics::SHELL === $event->topic && str_contains($event->turboStream, 'target="project-cards"')));
        self::assertNotNull($cards, 'No project cards were pushed.');

        return new Crawler(new Crawler($cards->turboStream)->filter('turbo-stream[target="project-cards"] template')->html());
    }

    /**
     * @return list<string>
     */
    private function linesOf(Crawler $page, string $project): array
    {
        return $page->filter(sprintf('[data-project="%s"] .overdue li', $project))->each(static fn (Crawler $line): string => $line->text());
    }
}
