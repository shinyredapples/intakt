<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\PublishBootHandOver;
use Intakt\Core\Review\Contract\PublishReviewCyclesHandOver;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\BootHandOverAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\BootHandOvers;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishBootHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishReviewCyclesHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishSizeHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverBootHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverReviewCyclesHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\RecoverSizeHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleClaim;
use Intakt\Core\Review\UseCase\PublishVerdict\ReviewCycleHandOvers;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOverAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOverClaim;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOvers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Intakt\Core\Watcher\Contract\HandedBackBoots;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPublishedAnswers;
use Intakt\Tests\Core\Lanes\UseCase\AdmitToReviewLane\QueuedCycleHandOvers;
use Intakt\Tests\Core\Lanes\UseCase\QueuePushedHead\QueuedSizeHandOvers;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// All three recoveries together over several passes, as the watcher runs them, because each alone cannot show that two of them overwrite each other's status in turn.
#[CoversClass(BootHandOvers::class)]
#[CoversClass(ReviewCycleHandOvers::class)]
#[CoversClass(SizeHandOvers::class)]
#[CoversClass(HandedBackBoots::class)]
#[CoversClass(HandedBackBoot::class)]
#[UsesClass(RecoverBootHandOver::class)]
#[UsesClass(RecoverReviewCyclesHandOver::class)]
#[UsesClass(RecoverSizeHandOver::class)]
#[UsesClass(BootHandOverAnswer::class)]
#[UsesClass(ReviewCycleAnswer::class)]
#[UsesClass(ReviewCycleClaim::class)]
#[UsesClass(SizeHandOverAnswer::class)]
#[UsesClass(SizeHandOverClaim::class)]
#[UsesClass(PublishBootHandOver::class)]
#[UsesClass(PublishReviewCyclesHandOver::class)]
#[UsesClass(PublishSizeHandOver::class)]
#[UsesClass(PublishBootHandOverHandler::class)]
#[UsesClass(PublishReviewCyclesHandOverHandler::class)]
#[UsesClass(PublishSizeHandOverHandler::class)]
#[UsesClass(LoopReviewComment::class)]
#[UsesClass(ChangePublications::class)]
#[UsesClass(GitHubPublishedAnswers::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(WatcherLineSubject::class)]
#[UsesClass(ConfiguredProjectModes::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(ReviewRounds::class)]
final class NewestHandOverTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';
    private const string CYCLES = 'Review cycles used up (4 of 4); handed over to the Maintainer';
    private const string SIZE = 'Change over the review size limit (216370 of 200000 characters); handed over to the Maintainer';
    private const string BOOT = 'This head failed to boot; handed over to the Maintainer';

    private ScriptedGitHub $github;
    private InMemoryLedger $rows;
    private RoundFixture $rounds;

    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver, self::CYCLES])]
    #[TestWith([LedgerEventKind::HeadSplitRequested, self::SIZE])]
    public function testAFailedBootAfterAnotherHandOverReplacesItsAnswerOnceForGood(LedgerEventKind $earlier, string $answer): void
    {
        $this->handedOver($earlier);
        $this->passes(2);
        $this->handedBack();

        $this->passes(3);

        self::assertSame([$answer, self::BOOT], $this->statuses());
    }

    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver, self::CYCLES])]
    #[TestWith([LedgerEventKind::HeadSplitRequested, self::SIZE])]
    public function testAnotherHandOverAfterAFailedBootReplacesItsAnswerOnceForGood(LedgerEventKind $later, string $answer): void
    {
        $this->handedBack();
        $this->passes(2);
        $this->handedOver($later);

        $this->passes(3);

        self::assertSame([self::BOOT, $answer], $this->statuses());
    }

    // Red CI ends the boot's hand-back, but it must not bring back the answer the boot replaced.
    #[TestWith([LedgerEventKind::ReviewCyclesHandedOver, self::CYCLES])]
    #[TestWith([LedgerEventKind::HeadSplitRequested, self::SIZE])]
    public function testRedCiAfterAFailedBootDoesNotBringBackTheOlderAnswer(LedgerEventKind $earlier, string $answer): void
    {
        $this->handedOver($earlier);
        $this->passes(1);
        $this->handedBack();
        $this->passes(1);
        $this->red(['read_again_at' => '2026-12-24T10:01:00+00:00']);

        $this->passes(2);

        self::assertSame([$answer, self::BOOT], $this->statuses());
    }

    /**
     * @param array<string, string|null> $red
     */
    #[TestWith([['cause' => 'boot_failed', 'reason' => 'refused', 'read_again_at' => '2026-12-24T10:02:00+00:00']])]
    #[TestWith([['read_again_at' => '2026-12-24T10:01:00+00:00']])]
    #[TestWith([['cause' => 'ci_cancelled', 'reason' => 'The run was cancelled.']])]
    public function testARedLineThatHandsNothingBackLeavesTheOlderHandOverStanding(array $red): void
    {
        $this->handedOver(LedgerEventKind::ReviewCyclesHandedOver);
        $this->red($red);

        $this->passes(2);

        self::assertSame([self::CYCLES], $this->statuses());
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
        $this->github->pullHead = self::HEAD;
        $this->rows = new InMemoryLedger();
        $this->rounds = new RoundFixture(self::getContainer());
    }

    private function handedOver(LedgerEventKind $kind): void
    {
        $numbers = LedgerEventKind::HeadSplitRequested === $kind ? ['characters' => 216370, 'limit' => 200000] : ['cycles' => 4, 'limit' => 4];
        $this->record($kind, $numbers, 'alpha');
    }

    private function handedBack(): void
    {
        $this->red(['read_again_at' => null, 'cause' => 'boot_failed', 'reason' => 'composer install failed']);
    }

    /**
     * @param array<string, string|null> $fields
     */
    private function red(array $fields): void
    {
        $this->record(LedgerEventKind::HeadRed, $fields, WatcherLineSubject::of('alpha', self::PULL));
    }

    /**
     * @param array<string, int|string|null> $fields
     */
    private function record(LedgerEventKind $kind, array $fields, string $subject): void
    {
        $payload = ['project' => 'alpha', 'change' => self::PULL, 'head' => self::HEAD, ...$fields];
        self::assertTrue($this->rows->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), $subject))->succeeded());
    }

    // Asked in the watcher's order and delivered after each pass, because the overwriting shows only once a later pass reads what the earlier one published.
    private function passes(int $count): void
    {
        $modes = new ConfiguredProjectModes(['alpha' => 'reviewer-for-loop']);
        $published = new PublishedReviews($modes, new HandedOverChanges($this->rows));
        $rounds = $this->rounds->transactions();
        $cycles = new ReviewCycleHandOvers($this->rows, $rounds, new NullLogger(), []);
        $listed = new OpenChange(new ChangeId(self::PULL), new CommitId(self::HEAD), new DateTimeImmutable('2026-12-24T10:00:00Z'));

        for ($pass = 0; $pass < $count; ++$pass) {
            [$cycleQueue, $sizeQueue, $bootQueue] = [new QueuedCycleHandOvers(), new QueuedSizeHandOvers(), new QueuedBootHandOvers()];
            new RecoverReviewCyclesHandOver($modes, $cycles, new ReviewCycleAnswer(), $this->github->publishedAnswers(), $cycleQueue)->recoverFor('alpha', $listed);
            new RecoverSizeHandOver($modes, new SizeHandOvers($this->rows, $rounds, new NullLogger()), new SizeHandOverAnswer(), $this->github->publishedAnswers(), $sizeQueue)->recoverFor('alpha', $listed);
            new RecoverBootHandOver($published, new BootHandOvers(new HandedBackBoots($this->rows), $rounds), new BootHandOverAnswer(), $this->github->publishedAnswers(), $bootQueue)->recoverFor('alpha', $listed);

            foreach ($cycleQueue->queued as $handOver) {
                new PublishReviewCyclesHandOverHandler($published, $this->github->forge(), new ChangePublications(new LockFactory(new InMemoryStore())), $cycles, new ReviewCycleAnswer(), new NullLogger())($handOver);
            }

            foreach ($sizeQueue->queued as $handOver) {
                new SizeHandOverDelivery($this->github, $this->rows, $rounds)->deliver($handOver);
            }

            foreach ($bootQueue->queued as $handOver) {
                new BootHandOverDelivery($this->github, $this->rows, $rounds)->deliver($handOver);
            }
        }
    }

    // Every status write in order, because one that comes back is the overwriting these tests look for.
    /**
     * @return list<mixed>
     */
    private function statuses(): array
    {
        return array_values(array_map(static fn (array $write): mixed => $write[1]['description'] ?? null, array_filter($this->github->writes, static fn (array $write): bool => str_ends_with($write[0], '/statuses/'.self::HEAD))));
    }
}
