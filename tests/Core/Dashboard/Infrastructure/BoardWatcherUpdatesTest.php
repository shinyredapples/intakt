<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Infrastructure\BoardWatcherUpdates;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\MercureLiveUpdates;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\RoundPublished;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use stdClass;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('persistence')]
#[CoversClass(BoardWatcherUpdates::class)]
final class BoardWatcherUpdatesTest extends KernelTestCase
{
    /** @var list<string> */
    private array $pushed = [];

    private RoundFixture $fixture;

    private EventDispatcherInterface $events;

    public function testRedCiTheWatcherReadAfterAPublishedApprovalMovesTheCardOnTheOpenBoard(): void
    {
        $this->watchedApproval();

        $this->watcherDecided(HeadAdmission::Red);
        $this->events->dispatch(new WorkerMessageHandledEvent(new Envelope(new stdClass()), 'scheduler_watcher'));

        self::assertSame(1, self::getContainer()->get(LedgerReviewPages::class)->cardBoard()->countOf(BoardColumn::InReview));
        self::assertStringContainsString('target="col-in-review"', implode('', $this->pushed));
    }

    public function testAWatchTickThatRecordedNoLinePushesNoBoard(): void
    {
        $this->watchedApproval();

        $this->events->dispatch(new WorkerMessageHandledEvent(new Envelope(new stdClass()), 'scheduler_watcher'));

        self::assertStringNotContainsString('target="board-headline"', implode('', $this->pushed));
    }

    protected function setUp(): void
    {
        $container = self::getContainer();
        $hub = new MockHub('http://localhost/hub', new StaticTokenProvider('token'), function (Update $update): string {
            $this->pushed[] = $update->getData();

            return 'update-'.count($this->pushed);
        });
        $container->set(LiveUpdates::class, new MercureLiveUpdates($hub, new NullLogger()));
        $this->fixture = new RoundFixture($container);
        $this->events = $container->get(EventDispatcherInterface::class);
    }

    private function watchedApproval(): void
    {
        $id = $this->fixture->publishRound(RoundFixture::CHANGE, new Verdict(Decision::Approve, [], [], []));
        self::getContainer()->get(SeenListings::class)->record('alpha', [
            new OpenChange(new ChangeId(RoundFixture::CHANGE), new CommitId(SampleIdentity::HEAD), $this->fixture->clock->now()),
        ], null);
        $this->events->dispatch(new RoundPublished($id));
        $this->pushed = [];
        $this->fixture->clock->sleep(60);
    }

    private function watcherDecided(HeadAdmission $admission): void
    {
        $now = $this->fixture->clock->now();
        $head = new OpenChange(new ChangeId(RoundFixture::CHANGE), new CommitId(SampleIdentity::NEW_HEAD), $now);
        new WatcherLedger($this->fixture->ledger(), events: $this->events)->headDecided('alpha', new HeadDecision($head, $admission, $now));
    }
}
