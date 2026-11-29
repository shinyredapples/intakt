<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Ai\Contract\CodexLoginState;
use Intakt\Core\Ai\Contract\ListedAccounts;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Domain\Health;
use Intakt\Core\Dashboard\Domain\HealthPiece;
use Intakt\Core\Dashboard\Domain\PieceState;
use Intakt\Core\Dashboard\Infrastructure\HealthReading;
use Intakt\Core\Dashboard\Infrastructure\HealthRoundUpdates;
use Intakt\Core\Dashboard\Infrastructure\HealthSince;
use Intakt\Core\Dashboard\Infrastructure\LiveHealth;
use Intakt\Core\Dashboard\Infrastructure\RememberedForgeVerdict;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\RoundProgress;
use Intakt\Core\Server\Contract\ServerStatus;
use Intakt\Plugin\GitHubForge\Contract\ForgeConnection;
use Intakt\Plugin\GitHubForge\Contract\ForgeConnectionVerdict;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Core\Server\RecordedAdminApi;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

#[CoversClass(HealthRoundUpdates::class)]
#[CoversClass(LiveHealth::class)]
#[UsesClass(HealthReading::class)]
#[UsesClass(HealthSince::class)]
#[UsesClass(Health::class)]
#[UsesClass(HealthPiece::class)]
#[UsesClass(PieceState::class)]
#[UsesClass(RememberedForgeVerdict::class)]
#[UsesClass(ForgeConnectionVerdict::class)]
#[UsesClass(LiveEvent::class)]
#[UsesClass(RoundProgress::class)]
final class HealthRoundUpdatesTest extends KernelTestCase
{
    private const string ROUND = '0199a5b4-0000-7000-8000-000000000001';

    private RecordedRoundUpdates $round;

    private PublishedLiveEvents $live;

    private BufferingLogger $log;

    public function testAChangedRoundPushesTheHealthPiecesOnTheShellTopicAfterTheRoundsOwnUpdate(): void
    {
        $this->updates(new RecordedAdminApi()->status())->roundChanged(Uuid::fromString(self::ROUND), new RoundProgress(1, 2, false));

        self::assertSame([DashboardTopics::SHELL], array_map(static fn (LiveEvent $event): string => $event->topic, $this->live->events));
        $stream = new Crawler($this->live->events[0]->turboStream);
        self::assertSame(['health-pieces', 'health-count'], $stream->filter('turbo-stream')->each(static fn (Crawler $action): ?string => $action->attr('target')));
        self::assertStringContainsString('Worker threads', $stream->filter('turbo-stream[target="health-pieces"]')->html());
    }

    public function testAPushedUpdateShowsAPieceThatFailedAsBrokenWithTheCountInTheSubTab(): void
    {
        $unhealthy = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();

        $this->updates($unhealthy)->roundChanged(Uuid::fromString(self::ROUND), new RoundProgress(1, 2, false));

        $stream = new Crawler($this->live->events[0]->turboStream);
        self::assertStringContainsString('the hub reports unhealthy', $stream->filter('turbo-stream[target="health-pieces"]')->html());
        self::assertStringContainsString('1 broken', $stream->filter('turbo-stream[target="health-count"]')->html());
    }

    public function testOtherRoundEventsReachOnlyTheRoundsOwnUpdatesAndPushNoHealth(): void
    {
        $round = Uuid::fromString(self::ROUND);
        $updates = $this->updates(new RecordedAdminApi()->status());

        $updates->toolCalled($round, 'reviewer-1', 'read_file');
        $updates->reviewerStarted($round, 'reviewer-1');
        $updates->summaryChanged($round);

        self::assertSame([], $this->live->events);
        self::assertSame(['tool reviewer-1 read_file', 'summary '.self::ROUND], $this->round->seen);
    }

    public function testAServerReadingThatFailsPushesNothingAndIsLogged(): void
    {
        $status = self::createStub(ServerStatus::class);
        $status->method('read')->willThrowException(new RuntimeException('admin api exploded'));

        $this->updates($status)->roundChanged(Uuid::fromString(self::ROUND), new RoundProgress(1, 2, false));

        self::assertSame([], $this->live->events);
        self::assertSame(['The health page was not published.'], array_map(static fn (mixed $record): mixed => is_array($record) ? ($record[1] ?? null) : null, $this->log->cleanLogs()));
    }

    protected function setUp(): void
    {
        $this->round = new RecordedRoundUpdates();
        $this->live = new PublishedLiveEvents();
        $this->log = new BufferingLogger();
    }

    private function updates(ServerStatus $status): HealthRoundUpdates
    {
        $twig = self::getContainer()->get(Environment::class);
        $redactor = self::getContainer()->get(Redactor::class);
        self::assertInstanceOf(Environment::class, $twig);
        self::assertInstanceOf(Redactor::class, $redactor);
        $forge = self::createStub(ForgeConnection::class);
        $forge->method('run')->willReturn(ForgeConnectionVerdict::withoutAnApp());
        $accounts = self::createStub(ListedAccounts::class);
        $accounts->method('of')->willReturn([]);
        $reading = new HealthReading(
            $status,
            new RememberedForgeVerdict($forge, new ArrayAdapter(), $redactor, new LockFactory(new InMemoryStore())),
            $accounts,
            self::createStub(CodexLoginState::class),
            $redactor,
            new HealthSince(new ArrayAdapter(), new MockClock()),
        );

        return new HealthRoundUpdates($this->round, new LiveHealth($reading, $twig, $this->live, $this->log));
    }
}
