<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\QueuePushedHead\SizePushedHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\ProjectSizeLimit;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewSizeLimit;
use Intakt\Core\Review\Contract\ReviewSizeLimits;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\LookAtHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequestsHandler;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\StatusLabels;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Watcher\RecordedPullRequests;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\MessageBusInterface;

// Whole ticks of the installed watcher over a real repository, because the size must come from the git read of the pushed commit and the hand-over must be what the Maintainer's command lists.
#[Group('persistence')]
#[CoversClass(LookAtHeads::class)]
#[CoversClass(SizePushedHead::class)]
#[UsesClass(WatchPullRequestsHandler::class)]
final class ReworkedHeadPastTheSplitTierTest extends KernelTestCase
{
    private const string PROJECT = 'widgets';
    private const string RECORDING_VARIABLE = 'WATCHER_RECORDING';
    private const int LIMIT = 40;

    private TemporaryRepository $repository;

    private string $recording;

    private string $sentBack;

    // One character past the limit in both colors, because a red head that is oversize must not go back to the Developer either.
    #[TestWith(['success'])]
    #[TestWith(['failure'])]
    public function testAReworkedHeadOneCharacterPastTheSplitTierIsHandedOverWithoutAReviewASendBackOrAHold(string $conclusion): void
    {
        $this->tickOnTheSentBackHead();

        $reworked = $this->rework(self::LIMIT + 1);
        $this->tickOn($reworked, $conclusion);
        $this->tickOn($reworked, $conclusion);

        self::assertSame([[$reworked, self::LIMIT + 1, self::LIMIT]], $this->sizesIn(LedgerEventKind::HeadSplitRequested));
        self::assertStringContainsString($reworked, $this->handedOverHeads());
        self::assertSame([[$this->sentBack], [], [], []], [$this->headsIn(LedgerEventKind::HeadRed), $this->headsIn(LedgerEventKind::HeadPending), $this->headsIn(LedgerEventKind::RoundQueued), $this->headsIn(LedgerEventKind::ReworkHeld)]);
        self::assertSame([], $this->headsIn(LedgerEventKind::ReworkAccepted));
    }

    public function testAReworkedHeadAtTheSplitTierIsMeasuredAgainAndGetsItsReview(): void
    {
        $this->tickOnTheSentBackHead();

        $reworked = $this->rework(self::LIMIT);
        $this->tickOn($reworked, 'success');

        self::assertSame([[$this->sentBack, 1, self::LIMIT], [$reworked, self::LIMIT, self::LIMIT]], $this->sizesIn(LedgerEventKind::HeadSized));
        self::assertSame([[], [$reworked]], [$this->sizesIn(LedgerEventKind::HeadSplitRequested), $this->headsIn(LedgerEventKind::RoundQueued)]);
        self::assertStringContainsString('No head is handed over.', $this->handedOverHeads());
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('composer.json', '{"name": "intakt-test/widgets"}');
        $this->repository->checkoutNewBranch('feature');
        $this->sentBack = $this->repository->commitFile('feature.php', "a\n");
        $this->recording = $this->repository->path.'.recording.json';
        $_SERVER[self::RECORDING_VARIABLE] = $_ENV[self::RECORDING_VARIABLE] = $this->recording;
        $this->watchTheRepository();
        EmptyDatabase::rowsIn(self::getContainer());
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::RECORDING_VARIABLE], $_ENV[self::RECORDING_VARIABLE]);
        new Filesystem()->remove($this->recording);
        $this->repository->remove();
        parent::tearDown();
    }

    // Before the first tick, because a service the container already made cannot be replaced; the sizing is the production one, given only the project and limit of this test.
    private function watchTheRepository(): void
    {
        $container = self::getContainer();
        $watched = [self::PROJECT => ['repository' => $this->repository->path, 'base' => 'main', 'task' => 'Review the change.']];
        $recorded = $this->service(RecordedPullRequests::class);
        $container->set(WatchedProjects::class, new WatchedProjects($watched, $recorded, $recorded));
        $container->set(ChangeAuthorship::class, self::createStub(ChangeAuthorship::class));
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn(new Panel([new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10)], QuorumPolicy::All));
        $container->set(Panels::class, $panels);
        $container->set(StatusLabels::class, new RecordedStatusLabels());
        $queries = $container->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $queries);
        $limits = new ReviewSizeLimits([new ProjectSizeLimit(self::PROJECT, new ReviewSizeLimit(self::LIMIT))]);
        $container->set(PushedHeadSizing::class, new SizePushedHead($queries, $watched, $limits, new ReviewLaneHeads($this->service(EntityManagerInterface::class)), $this->service(Ledger::class), self::createStub(IssueOfChange::class), new MockClock(), new NullLogger()));
    }

    private function tickOnTheSentBackHead(): void
    {
        $this->tickOn($this->sentBack, 'failure');

        self::assertSame([$this->sentBack], $this->headsIn(LedgerEventKind::HeadRed));
    }

    // The whole change then measures exactly this many characters, because the first head already added one.
    private function rework(int $characters): string
    {
        return $this->repository->commitFile('rework.php', str_repeat('b', $characters - 1)."\n");
    }

    // By an untrusted author, so the tick boots nothing and needs no container engine.
    private function tickOn(string $head, string $conclusion): void
    {
        $at = $head === $this->sentBack ? '2026-11-01T00:00:00+00:00' : '2026-11-02T00:00:00+00:00';
        new Filesystem()->dumpFile($this->recording, json_encode([
            'pulls' => [['number' => 12, 'title' => 'feat: add the widget', 'head' => ['sha' => $head], 'updated_at' => $at, 'author_trusted' => false]],
            'workflow_runs' => [['name' => 'ci', 'event' => 'pull_request', 'head_sha' => $head, 'created_at' => $at, 'status' => 'completed', 'conclusion' => $conclusion]],
        ], JSON_THROW_ON_ERROR));

        $this->service(WatchPullRequestsHandler::class)(new WatchPullRequests(self::PROJECT));
    }

    /**
     * @return list<array{?string, ?int, ?int}>
     */
    private function sizesIn(LedgerEventKind $kind): array
    {
        return array_map(static fn (PayloadFields $fields): array => [$fields->text('head'), $fields->number('characters'), $fields->number('limit')], $this->rowsOf($kind));
    }

    /**
     * @return list<?string>
     */
    private function headsIn(LedgerEventKind $kind): array
    {
        return array_map(static fn (PayloadFields $fields): ?string => $fields->text('head'), $this->rowsOf($kind));
    }

    /**
     * @return list<PayloadFields>
     */
    private function rowsOf(LedgerEventKind $kind): array
    {
        return array_map(static fn (RecordedEvent $row): PayloadFields => PayloadFields::of($row), array_values([...$this->service(Ledger::class)->readOfKind($kind)]));
    }

    private function handedOverHeads(): string
    {
        $kernel = self::$kernel;
        self::assertInstanceOf(KernelInterface::class, $kernel);
        $tester = new CommandTester(new Application($kernel)->find('intakt:lanes:handed-over'));
        self::assertSame(Command::SUCCESS, $tester->execute([]));

        return $tester->getDisplay();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }
}
