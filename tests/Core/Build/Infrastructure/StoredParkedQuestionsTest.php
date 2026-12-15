<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Intakt\Core\Build\Contract\ParkedChoice;
use Intakt\Core\Build\Contract\ParkedQuestion;
use Intakt\Core\Build\Contract\ParkedTask;
use Intakt\Core\Build\Contract\QuestionedHead;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Build\Infrastructure\StoredParkedQuestions;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Infrastructure\UtcDateTimeImmutableType;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Tests\Core\Build\ParkedTaskTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(StoredParkedQuestions::class)]
#[CoversClass(QuestionedHead::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(PayloadFields::class)]
#[CoversClass(ParkedQuestion::class)]
#[CoversClass(ParkedChoice::class)]
#[CoversClass(ParkedTask::class)]
#[UsesClass(ParkedTaskRecord::class)]
#[UsesClass(BuildQuestion::class)]
#[UsesClass(UtcDateTimeImmutableType::class)]
final class StoredParkedQuestionsTest extends TestCase
{
    private const string RUN = '3c9a7b52-1e4d-4f6a-8b2c-5d7e9f0a1b3c';

    private const string NEWER_RUN = '7d1e2f30-4a5b-4c6d-8e9f-0a1b2c3d4e5f';

    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string KEEP = '{"question":"Keep the old flag?","choices":["keep it","drop it"],"recommendation":"drop it"}';

    private Connection $connection;

    public function testAParkedTaskGivesItsQuestionChoicesRecommendationAndTime(): void
    {
        $this->park('alpha', 7, '{"question":"Keep the old flag?","choices":["keep it","drop it"],"recommendation":"drop it"}');

        $question = $this->questions()->of('alpha', 7);

        self::assertEquals(new ParkedQuestion('Keep the old flag?', [new ParkedChoice('keep it'), new ParkedChoice('drop it')], 'drop it', new DateTimeImmutable('2026-11-20 10:00:00'), self::RUN), $question);
    }

    public function testAParkedTaskGivesItsChoicesAsParkedChoicesInStoredOrder(): void
    {
        $this->park('alpha', 7, '{"question":"Which one?","choices":["zeta","alpha","mid"],"recommendation":"mid"}');

        $question = $this->questions()->of('alpha', 7);

        self::assertInstanceOf(ParkedQuestion::class, $question);
        self::assertSame(['zeta', 'alpha', 'mid'], array_map(static fn (ParkedChoice $choice): string => $choice->text, $question->choices));
    }

    public function testATaskThatIsNotParkedGivesNoQuestion(): void
    {
        $this->park('alpha', 7, '{"question":"Keep the old flag?","choices":["a","b"],"recommendation":"a"}');

        $questions = $this->questions();

        self::assertSame([null, null], [$questions->of('alpha', 8), $questions->of('beta', 7)]);
    }

    public function testARowWhoseShortestHandBackIsExactlyAtTheLimitGivesItsQuestion(): void
    {
        $room = BuildQuestion::MAX_BYTES - strlen((string) json_encode(['question' => '', 'choices' => ['a', 'b'], 'recommendation' => 'a']));
        $question = str_repeat('"', intdiv($room, 2)).str_repeat('q', $room % 2);
        $handBack = (string) json_encode(['question' => $question, 'choices' => ['a', 'b'], 'recommendation' => 'a']);
        $this->park('alpha', 7, $handBack);

        self::assertSame([BuildQuestion::MAX_BYTES, $question], [strlen($handBack), $this->questions()->of('alpha', 7)?->question]);
    }

    public function testTheTasksParkedInAProjectComeLowestFirstAndNoneOfAnotherProject(): void
    {
        foreach ([['alpha', 12], ['beta', 3], ['alpha', 4]] as [$project, $task]) {
            $this->park($project, $task, '{"question":"Keep?","choices":["a","b"],"recommendation":"a"}');
        }

        self::assertEquals([new ParkedTask(4), new ParkedTask(12)], $this->questions()->tasksOf('alpha'));
    }

    /**
     * @return iterable<string, array{array<string, ?string>}>
     */
    public static function malformedRows(): iterable
    {
        yield 'a question that is no JSON' => [['question' => 'Keep?']];
        yield 'a question that is no text' => [['question' => '42']];
        yield 'no choices' => [['choices' => '[]']];
        yield 'choices that are no list' => [['choices' => '{"a":"b"}']];
        yield 'choices that are an object with a list\'s keys' => [['choices' => '{"0":"a","1":"b"}']];
        yield 'choices that are no JSON' => [['choices' => 'a, b']];
        yield 'a choice that is empty' => [['choices' => '["a",""]']];
        yield 'a choice that is only spaces' => [['choices' => '["a"," "]']];
        yield 'a choice that is not trimmed' => [['choices' => '["a"," b"]']];
        yield 'choices that name one twice' => [['choices' => '["a","a"]']];
        yield 'a question that is empty' => [['question' => '""']];
        yield 'a question that is not trimmed' => [['question' => '" Keep?"']];
        yield 'a recommendation that is empty' => [['recommendation' => '""']];
        yield 'a recommendation that is not one of the choices' => [['recommendation' => '"c"']];
        yield 'no run' => [['run' => null]];
        yield 'a run that is no run id' => [['run' => 'run-1']];
        yield 'a choice that is no text' => [['choices' => '["a",1]']];
        yield 'a recommendation that is no text' => [['recommendation' => 'null']];
        yield 'a time that is no time' => [['parked_at' => 'yesterday-ish']];
        yield 'a time with a NUL character' => [['parked_at' => "2026-11-20 10:00:00\0"]];
        yield 'a question longer than a hand-back' => [['question' => self::textOf(8193)]];
        yield 'a choice longer than a hand-back' => [['choices' => '["a",'.self::textOf(8193).']']];
        yield 'a recommendation longer than a hand-back' => [['choices' => '['.self::textOf(8193).']', 'recommendation' => self::textOf(8193)]];
        yield 'texts that are together longer than a hand-back' => [['question' => self::textOf(4000), 'choices' => '["a",'.self::textOf(4192).']']];
        yield 'texts whose shortest hand-back escapes them past the limit' => [['question' => '"'.str_repeat('\\"', 4096).'"']];
    }

    /**
     * @param array<string, ?string> $broken
     */
    #[DataProvider('malformedRows')]
    public function testARowOutsideTheShapeTheParkingWritesGivesNoQuestion(array $broken): void
    {
        $this->park('alpha', 7, '{"question":"Keep?","choices":["a","b"],"recommendation":"a"}');
        $this->connection->update(ParkedTaskRecord::TABLE, $broken, ['project' => 'alpha']);

        self::assertNull($this->questions()->of('alpha', 7));
    }

    public function testTheReworkQuestionOfAStoredRowHoldsUpTheHeadItsRunWasSentToFix(): void
    {
        $this->park('alpha', 7, self::KEEP);

        self::assertEquals([new QuestionedHead(self::HEAD)], $this->questions($this->parkedOnThePull())->headsHeldUpOn('alpha', 'https://github.com/Acme/Widgets/pull/7#top'));
    }

    public function testAParkingLineOfARunWhoseQuestionWasReplacedHoldsUpNoHead(): void
    {
        $this->parkByTheNewerRun();

        self::assertSame([], $this->questions($this->parkedOnThePull())->headsHeldUpOn('alpha', self::PULL));
    }

    public function testAParkingLineThatNamesNoPullRequestHoldsUpNoHead(): void
    {
        $this->park('alpha', 7, self::KEEP);

        self::assertSame([], $this->questions(new BuildRun('alpha', 7, self::RUN)->parkedPayload())->headsHeldUpOn('alpha', self::PULL));
    }

    public function testAQuestionOfAnotherPullRequestHoldsUpNoHeadOfThisOne(): void
    {
        $this->park('alpha', 7, self::KEEP);

        self::assertSame([], $this->questions($this->parkedOnThePull(change: 'https://github.com/acme/widgets/pull/8'))->headsHeldUpOn('alpha', self::PULL));
    }

    public function testAParkingLineOfAnotherTaskOrProjectHoldsUpNoHead(): void
    {
        $this->park('alpha', 7, self::KEEP);
        $otherProject = (string) json_encode(['project' => 'beta', 'task' => '7', 'run' => self::RUN, 'change' => self::PULL, 'head' => self::HEAD]);

        self::assertSame([], $this->questions($this->parkedOnThePull(task: 8), $otherProject)->headsHeldUpOn('alpha', self::PULL));
    }

    public function testAProjectWithoutAStoredQuestionHoldsUpNoHead(): void
    {
        $this->park('beta', 7, self::KEEP);

        self::assertSame([], $this->questions($this->parkedOnThePull())->headsHeldUpOn('alpha', self::PULL));
    }

    protected function setUp(): void
    {
        $this->connection = ParkedTaskTable::inMemory();
    }

    private static function textOf(int $bytes): string
    {
        return '"'.str_repeat('x', $bytes).'"';
    }

    private function park(string $project, int $task, string $question): void
    {
        $record = new ParkedTaskRecord($project, $task, BuildQuestion::fromHandedBack($question), new DateTimeImmutable('2026-11-20 10:00:00'), self::RUN);
        $this->connection->insert(ParkedTaskRecord::TABLE, $record->row(), ParkedTaskRecord::rowTypes());
    }

    private function parkByTheNewerRun(): void
    {
        $record = new ParkedTaskRecord('alpha', 7, BuildQuestion::fromHandedBack(self::KEEP), new DateTimeImmutable('2026-11-20 10:00:00'), self::NEWER_RUN);
        $this->connection->insert(ParkedTaskRecord::TABLE, $record->row(), ParkedTaskRecord::rowTypes());
    }

    // The ledger hands back every line it is given, whatever the read asks, so the store's own checks decide which lines count.
    private function questions(string ...$parkingPayloads): StoredParkedQuestions
    {
        $lines = array_map(static fn (string $payload): RecordedEvent => new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::TaskParked, $payload), new DateTimeImmutable('2026-11-20 10:00:00')), array_values($parkingPayloads));
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturn(new RecordedEvents($lines));

        return new StoredParkedQuestions($this->connection, $ledger);
    }

    private function parkedOnThePull(string $run = self::RUN, string $change = self::PULL, int $task = 7): string
    {
        return new BuildRun(
            'alpha',
            $task,
            $run,
            change: new ChangeId($change),
            head: self::HEAD,
        )->parkedPayload();
    }
}
