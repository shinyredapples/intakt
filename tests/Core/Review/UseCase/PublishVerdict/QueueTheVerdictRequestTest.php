<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\ProtectedClass;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictNeed;
use Intakt\Core\Review\Domain\ChangeRound;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict as ReviewerAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\QueueTheVerdictRequest;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictNeeds;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;

#[CoversClass(QueueTheVerdictRequest::class)]
#[CoversClass(VerdictNeeds::class)]
final class QueueTheVerdictRequestTest extends TestCase
{
    private const string CHANGE = 'https://github.com/acme/widget/pull/7';

    private InMemoryLedger $ledger;

    /** @var list<object> */
    private array $queued = [];

    /**
     * @return iterable<string, array{?ProtectedClass, ?VerdictNeed}>
     */
    public static function classes(): iterable
    {
        yield 'loosens' => [ProtectedClass::Loosens, VerdictNeed::LooseningClass];
        yield 'none, which counts as loosening' => [null, VerdictNeed::MissingClass];
        yield 'neutral' => [ProtectedClass::Neutral, null];
        yield 'tightens' => [ProtectedClass::Tightens, null];
    }

    #[DataProvider('classes')]
    public function testACodeReviewersClassDecidesWhetherTheOwnerIsAskedAbout(?ProtectedClass $class, ?VerdictNeed $need): void
    {
        $reviewer = $this->reviewerWith('correctness', new Verdict(
            Decision::Approve,
            [],
            [],
            [],
            protected: $class,
            protected_reason: 'Why.',
        ));
        $this->handOver();

        $this->receive($reviewer);

        $expected = $need instanceof VerdictNeed ? [new AskAboutVerdict($reviewer->round()->id()->toRfc4122(), $reviewer->round()->identity()->commits->head, $need, 'correctness', 'Why.')] : [];
        self::assertEquals($expected, $this->queued);
    }

    public function testTheTechnicalWritersClassAsksNothing(): void
    {
        $reviewer = $this->reviewerWith(ReviewerRole::TECHNICAL_WRITER, new Verdict(Decision::Approve, [], [], [], protected: ProtectedClass::Loosens));
        $this->handOver();

        $this->receive($reviewer);

        self::assertSame([], $this->queued);
    }

    public function testAFailedReviewIsNoVerdictAndAsksNothing(): void
    {
        $reviewer = $this->reviewerWith('correctness', Verdict::unreadApproval());
        $this->handOver();

        $this->receive($reviewer);

        self::assertSame([], $this->queued);
    }

    public function testAPullRequestTheLoopAsksAboutItselfAsksNothing(): void
    {
        $reviewer = $this->reviewerWith('correctness', new Verdict(Decision::Approve, [], [], [], protected: ProtectedClass::Loosens));

        $this->receive($reviewer);

        self::assertSame([], $this->queued);
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
        $this->queued = [];
    }

    /**
     * @param non-empty-string $role
     */
    private function reviewerWith(string $role, Verdict $verdict): RoundReviewer
    {
        $round = new ReviewRound(Uuid::v7(), new ReviewTarget(new ReviewSubject('alpha', __DIR__, 'Add the thing.', 'diff --git a/a b/a'), SampleIdentity::any()), new ChangeRound(self::CHANGE, 1, '[]'));
        $round->addReviewer(new UuidV7(), new PanelReviewer(new ReviewerRole($role, 'Look.'), new ReviewerModel(Tier::Standard, Provider::Anthropic), 1));
        $reviewer = $round->reviewers()[0];
        $reviewer->recordVerdict(StoredSerializerFactory::create()->serialize(ReviewerAnswer::fromVerdict($verdict), JsonEncoder::FORMAT), null);

        return $reviewer;
    }

    private function handOver(): void
    {
        new WatcherLedger($this->ledger)->changeHandedToIntakt('alpha', new OpenChange(new ChangeId(self::CHANGE), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-12-30T00:00:00+00:00')));
    }

    private function receive(RoundReviewer $reviewer): void
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->queued[] = $message;

            return new Envelope($message);
        });

        new QueueTheVerdictRequest(new HandedOverChanges($this->ledger), $bus, new VerdictNeeds(new StoredVerdicts(StoredSerializerFactory::create())))($this->completed($reviewer));
    }

    /**
     * @return CompletedEvent<object>
     */
    private function completed(object $subject): CompletedEvent
    {
        return new CompletedEvent($subject, new Marking());
    }
}
