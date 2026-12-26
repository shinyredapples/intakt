<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\RetryReview;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Review\Contract\HeadVerdict;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewRetries;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Infrastructure\StoredReviewRetries;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\RetryReview\ParkedHeads;
use Intakt\Core\Watcher\UseCase\RetryReview\RetriedHead;
use Intakt\Core\Watcher\UseCase\RetryReview\RetryReview;
use Intakt\Core\Watcher\UseCase\RetryReview\RetryReviewCommand;
use Intakt\Core\Watcher\UseCase\RetryReview\ReviewRetryRefused;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchedProjects;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatchPullRequests;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\StatusLabels;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Lanes\WithinTheSizeLimit;
use Intakt\Tests\Core\Watcher\RecordedPullRequests;
use Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests\RecordedStatusLabels;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// The installed command over a recorded pull request and real watcher ticks, with an untrusted author so no head is booted, because what counts is the round the tick stores for the head.
#[CoversClass(RetryReviewCommand::class)]
#[CoversClass(RetryReview::class)]
#[CoversClass(ParkedHeads::class)]
#[CoversClass(RetriedHead::class)]
#[CoversClass(ReviewRetryRefused::class)]
#[CoversClass(StartedRounds::class)]
#[CoversClass(StartedRound::class)]
#[UsesClass(StoredReviewRetries::class)]
#[UsesClass(HeadVerdict::class)]
#[Group('persistence')]
final class RetryReviewCommandTest extends KernelTestCase
{
    private const string PROJECT = 'widgets';
    private const string CHANGE = '12';
    private const string RECORDING_VARIABLE = 'WATCHER_RECORDING';

    private TemporaryRepository $repository;

    private string $recording;

    private string $head;

    private string $first;

    public function testAHeadWhoseRoundEndedWithoutAPublishedVerdictGetsAFreshRound(): void
    {
        $tester = $this->retry([self::CHANGE]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertNotSame($this->first, $this->roundOfTheHead());
        self::assertStringContainsString('Started review round '.$this->roundOfTheHead().' on head '.$this->head, $tester->getDisplay());
    }

    public function testAHeadWhosePublishedVerdictIsAnErrorGetsAFreshRoundWhenTheHeadIsNamed(): void
    {
        $this->publish(HeadStatus::Error);

        $tester = $this->retry([self::CHANGE, $this->head]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertNotSame($this->first, $this->roundOfTheHead());
        self::assertSame(2, $this->storedRounds());
    }

    #[DataProvider('verdictsThatStand')]
    public function testAHeadWithAPublishedVerdictThatStandsIsRefused(HeadStatus $status): void
    {
        $this->publish($status);

        $tester = $this->retry([self::CHANGE]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('status '.$status->value, $tester->getDisplay());
        self::assertSame([$this->first, 1], [$this->roundOfTheHead(), $this->storedRounds()]);
    }

    /**
     * @return iterable<string, array{HeadStatus}>
     */
    public static function verdictsThatStand(): iterable
    {
        yield 'approval' => [HeadStatus::Success];
        yield 'request for changes' => [HeadStatus::Failure];
        yield 'owner ask' => [HeadStatus::Pending];
    }

    public function testAHeadThatIsNotTheCurrentOneIsRefused(): void
    {
        $tester = $this->retry([self::CHANGE, str_repeat('f', 40)]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame([$this->first, 1], [$this->roundOfTheHead(), $this->storedRounds()]);
    }

    public function testAPullRequestNoWatchedProjectListsIsRefused(): void
    {
        $tester = $this->retry(['99']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('No watched project lists 99', $tester->getDisplay());
    }

    // The retry runs the watcher's own tick, so a head whose CI turned red gets no fresh round from it.
    public function testAHeadWhoseCiTurnedRedGetsNoFreshRound(): void
    {
        $this->recordPullRequest('failure');

        $tester = $this->retry([self::CHANGE]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Asked for a fresh round', $tester->getDisplay());
        self::assertSame([$this->first, 1], [$this->roundOfTheHead(), $this->storedRounds()]);
    }

    // Forced order, because the verdict must land after the command read the head as unpublished and before the tick starts the fresh round.
    public function testAVerdictPublishedAfterTheAskKeepsItsRoundAndStartsNone(): void
    {
        $this->assertRefusedByAVerdictPublishedSince($this->retryReviewBeforeTheTick(fn () => $this->publish(HeadStatus::Success)));
    }

    // Forced order with the row found stale as well, because a head that moved away and returned since the ask must not let its stale row hide the verdict.
    public function testAVerdictPublishedAfterTheAskKeepsTheRoundOfAHeadThatMovedAndReturned(): void
    {
        $this->assertRefusedByAVerdictPublishedSince($this->retryReviewBeforeTheTick(function (): void {
            $this->entities()->getConnection()->executeStatement('UPDATE watcher_started_round SET stale = ?', [true], ['boolean']);
            $this->publish(HeadStatus::Failure);
        }));
    }

    // Forced order with an error published meanwhile, because the same guard must still let the fresh round start then.
    public function testAnErrorPublishedAfterTheAskStillLetsTheFreshRoundStart(): void
    {
        $retried = $this->retryReviewBeforeTheTick(fn () => $this->publish(HeadStatus::Error))->retry(self::CHANGE, null);

        self::assertSame([$this->first, $this->roundOfTheHead()], [$retried->replaced, $retried->fresh]);
        self::assertNotSame($this->first, $this->roundOfTheHead());
    }

    // Forced order, because the forge must move the head after the command read the recorded listing and before the tick lists it again.
    public function testAHeadThatMovedBeforeTheTickIsRefused(): void
    {
        $retry = $this->retryReviewBeforeTheTick(function (): void {
            $this->repository->checkout('feature');
            $moved = $this->repository->commitFile('src/Other.php', "<?php\n");
            $this->repository->checkout('main');
            $this->recordPullRequest('success', $moved);
        });

        self::assertMatchesRegularExpression('/^The head of 12 is [0-9a-f]{40}, not '.$this->head.', so no round starts\.$/', $this->refusalOf($retry));
    }

    // Forced order, because the forge must close the pull request after the command read the recorded listing and before the tick lists it again.
    public function testAPullRequestClosedBeforeTheTickIsRefused(): void
    {
        $retry = $this->retryReviewBeforeTheTick(fn () => new Filesystem()->dumpFile($this->recording, json_encode(['pulls' => [], 'workflow_runs' => []], JSON_THROW_ON_ERROR)));

        self::assertSame('No watched project lists 12 as an open pull request, so no round starts.', $this->refusalOf($retry));
    }

    // A running round still holds its review slot and may still publish, so a fresh round must not take its row.
    public function testAHeadWhoseRoundHasNotEndedIsRefused(): void
    {
        $this->entities()->getConnection()->executeStatement('UPDATE watcher_started_round SET round_ended = ?', [false], ['boolean']);

        $tester = $this->retry([self::CHANGE]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('has not ended', $tester->getDisplay());
        self::assertSame([$this->first, 1, false], [$this->roundOfTheHead(), $this->storedRounds(), $this->storedRound()->retryWasRequested()]);
    }

    // The ask lives on the watcher's row, so a head without one could not carry it to the start that reads the verdict again.
    public function testAHeadTheWatcherStartedNoRoundOnIsRefused(): void
    {
        $this->entities()->getConnection()->executeStatement('DELETE FROM watcher_started_round');

        $tester = $this->retry([self::CHANGE, $this->head]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('started no round', $tester->getDisplay());
        self::assertSame([0, 1], [$this->startedRows(), $this->storedRounds()]);
    }

    // Refused like any head without a round, because a failed boot of an earlier commit says nothing about the head the pull request shows now.
    public function testAFailedBootOfAnotherCommitDoesNotMakeTheHeadEligible(): void
    {
        $this->entities()->getConnection()->executeStatement('DELETE FROM watcher_started_round');
        $this->parkForAFailedBoot(str_repeat('e', 40));

        $tester = $this->retry([self::CHANGE]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('started no round', $tester->getDisplay());
    }

    // A verdict of a round nobody withdrew, as one started by hand leaves it, because only the withdrawn ones of a failed boot no longer stand.
    public function testAParkedHeadWhosePublishedVerdictWasNotWithdrawnIsRefused(): void
    {
        $this->publish(HeadStatus::Success);
        $this->entities()->getConnection()->executeStatement('DELETE FROM watcher_started_round');
        $this->parkForAFailedBoot($this->head);

        $tester = $this->retry([self::CHANGE]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('status success', $tester->getDisplay());
        self::assertSame([0, 1], [$this->startedRows(), $this->storedRounds()]);
    }

    // A parked head that cannot be booted has not recovered, although the same author's fresh head is reviewed unbooted.
    public function testAParkedHeadOfAnUntrustedAuthorGetsNoRoundWithoutABoot(): void
    {
        $this->entities()->getConnection()->executeStatement('DELETE FROM watcher_started_round');
        $this->parkForAFailedBoot($this->head);

        $tester = $this->retry([self::CHANGE]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('did not pass its boot', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame([0, 1], [$this->startedRows(), $this->storedRounds()]);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('composer.json', '{"name": "intakt-test/widgets"}');
        $this->repository->checkoutNewBranch('feature');
        $this->head = $this->repository->commitFile('src/Thing.php', "<?php\n");
        $this->repository->checkout('main');
        $this->recording = $this->repository->path.'.recording.json';
        $this->recordPullRequest('success');
        $_SERVER[self::RECORDING_VARIABLE] = $_ENV[self::RECORDING_VARIABLE] = $this->recording;
        $this->scriptTheForge();
        EmptyDatabase::rowsIn(self::getContainer());
        $this->first = $this->firstRoundEndedWithoutAVerdict();
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::RECORDING_VARIABLE], $_ENV[self::RECORDING_VARIABLE]);
        new Filesystem()->remove($this->recording);
        $this->repository->remove();
        parent::tearDown();
    }

    // Before anything reads the container, because a service it already made cannot be replaced.
    private function scriptTheForge(): void
    {
        $container = self::getContainer();
        $recorded = $container->get(RecordedPullRequests::class);
        self::assertInstanceOf(RecordedPullRequests::class, $recorded);
        $container->set(WatchedProjects::class, new WatchedProjects([self::PROJECT => ['repository' => $this->repository->path, 'base' => 'main', 'task' => 'Review the change against its title.']], $recorded, $recorded));
        $container->set(ChangeAuthorship::class, self::createStub(ChangeAuthorship::class));
        $container->set(PushedHeadSizing::class, new WithinTheSizeLimit());
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn(new Panel([new PanelReviewer(new ReviewerRole('core', 'Review the change.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 10)], QuorumPolicy::All));
        $container->set(Panels::class, $panels);
        $container->set(StatusLabels::class, new RecordedStatusLabels());
    }

    private function recordPullRequest(string $ci, ?string $head = null): void
    {
        $at = '2026-11-01T00:00:00+00:00';
        $head ??= $this->head;
        new Filesystem()->dumpFile($this->recording, json_encode([
            'pulls' => [['number' => 12, 'title' => 'fix: keep the thing', 'head' => ['sha' => $head], 'updated_at' => $at, 'author_trusted' => false]],
            'workflow_runs' => [['name' => 'ci', 'event' => 'pull_request', 'head_sha' => $head, 'created_at' => $at, 'status' => 'completed', 'conclusion' => $ci]],
        ], JSON_THROW_ON_ERROR));
    }

    // Ended like a round whose judging failed, so it no longer holds the review slot and has no verdict on the forge.
    private function firstRoundEndedWithoutAVerdict(): string
    {
        $this->service(MessageBusInterface::class)->dispatch(new WatchPullRequests(self::PROJECT));
        $first = $this->roundOfTheHead();
        $this->entities()->getConnection()->transactional(fn () => $this->service(ReviewSlots::class)->ended($first));

        return $first;
    }

    private function publish(HeadStatus $status): void
    {
        $rounds = $this->service(ReviewRounds::class);
        $rounds->recordPublication($rounds->stored($this->first), $status, OwnerFindings::None);
    }

    private function parkForAFailedBoot(string $head): void
    {
        $open = new OpenChange(new ChangeId(self::CHANGE), new CommitId($head), new DateTimeImmutable('2026-11-01T00:00:00+00:00'));
        $this->service(WatcherLedger::class)->headDecided(self::PROJECT, new HeadDecision($open, HeadAdmission::Green)->sentBackFor(new FailedBoot('composer install failed.')));
    }

    /**
     * @param list<string> $arguments
     */
    private function retry(array $arguments): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('intakt:review:retry'));
        $tester->execute(array_combine(array_slice(['change', 'head'], 0, count($arguments)), $arguments));

        return $tester;
    }

    /**
     * @param Closure(): void $meanwhile
     */
    private function retryReviewBeforeTheTick(Closure $meanwhile): RetryReview
    {
        $bus = $this->service(MessageBusInterface::class);
        $publishing = new readonly class($bus, $meanwhile) implements MessageBusInterface {
            public function __construct(private MessageBusInterface $bus, private Closure $meanwhile)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                ($this->meanwhile)();

                return $this->bus->dispatch($message, $stamps);
            }
        };

        return new RetryReview(
            $this->service(WatchedProjects::class),
            $this->service(FindChangedPullRequests::class),
            $this->service(ReviewRetries::class),
            $this->service(StartedRounds::class),
            $this->service(ParkedHeads::class),
            $this->service(PendingHeads::class),
            $this->entities(),
            $publishing,
            new NullLogger(),
        );
    }

    private function assertRefusedByAVerdictPublishedSince(RetryReview $retry): void
    {
        self::assertStringContainsString('was published before the fresh round could start', $this->refusalOf($retry));
        self::assertSame([$this->first, 1, false], [$this->roundOfTheHead(), $this->storedRounds(), $this->storedRound()->retryWasRequested()]);
    }

    private function refusalOf(RetryReview $retry): string
    {
        try {
            $retry->retry(self::CHANGE, null);
        } catch (ReviewRetryRefused $refused) {
            return $refused->getMessage();
        }

        self::fail('The retry must be refused.');
    }

    private function roundOfTheHead(): string
    {
        return $this->storedRound()->roundId();
    }

    private function storedRound(): StartedRound
    {
        $entities = $this->entities();
        $entities->clear();
        $round = $entities->getRepository(StartedRound::class)->findOneBy(['project' => self::PROJECT, 'change' => self::CHANGE, 'head' => $this->head]);
        self::assertInstanceOf(StartedRound::class, $round);

        return $round;
    }

    private function startedRows(): int
    {
        return $this->entities()->getRepository(StartedRound::class)->count([]);
    }

    private function storedRounds(): int
    {
        $count = $this->entities()->getConnection()->fetchOne('SELECT COUNT(*) FROM review_round');
        self::assertIsNumeric($count);

        return (int) $count;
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

    private function entities(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }
}
