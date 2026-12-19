<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Types\TypeRegistry;
use Intakt\Core\Build\Contract\ParkedChoice;
use Intakt\Core\Build\Contract\ParkedQuestion;
use Intakt\Core\Build\Contract\ParkedTask;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Build\Infrastructure\StoredParkedQuestions;
use Intakt\Core\Ledger\Infrastructure\UtcDateTimeImmutableType;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Core\Build\ParkedTaskTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

#[CoversClass(StoredParkedQuestions::class)]
#[CoversClass(ParkedQuestion::class)]
#[CoversClass(ParkedChoice::class)]
#[CoversClass(ParkedTask::class)]
#[UsesClass(ParkedTaskRecord::class)]
#[UsesClass(BuildQuestion::class)]
#[UsesClass(UtcDateTimeImmutableType::class)]
#[CoversClass(PullRequestHead::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CommitId::class)]
final class StoredParkedQuestionsTest extends TestCase
{
    private const string RUN = '3c9a7b52-1e4d-4f6a-8b2c-5d7e9f0a1b3c';

    private const string CHANGE = 'https://github.com/acme/widgets/pull/10';

    private const string HEAD = '0123456789abcdef0123456789abcdef01234567';

    private Connection $connection;

    public function testAParkedTaskGivesItsQuestionChoicesRecommendationAndTime(): void
    {
        $this->park('alpha', 7, '{"question":"Keep the old flag?","choices":["keep it","drop it"],"recommendation":"drop it"}');

        $question = new StoredParkedQuestions($this->connection)->of('alpha', 7);

        self::assertEquals(new ParkedQuestion('Keep the old flag?', [new ParkedChoice('keep it'), new ParkedChoice('drop it')], 'drop it', new DateTimeImmutable('2026-11-20 10:00:00'), self::RUN), $question);
    }

    public function testAReworkQuestionGivesThePullRequestAndHeadItWasParkedOn(): void
    {
        $this->parkOnTheHead();

        $question = new StoredParkedQuestions($this->connection)->of('alpha', 7);

        self::assertEquals(new PullRequestHead(new ChangeId(self::CHANGE), new CommitId(self::HEAD)), $question?->pullRequestHead);
    }

    public function testARowWithARunAndNoPullRequestOrHeadStillGivesItsQuestionByTask(): void
    {
        $this->park('alpha', 7, '{"question":"Keep?","choices":["a","b"],"recommendation":"a"}');
        $this->connection->update(ParkedTaskRecord::TABLE, ['change_id' => null, 'head_hash' => null], ['project' => 'alpha']);

        $question = new StoredParkedQuestions($this->connection)->of('alpha', 7);

        self::assertSame(['Keep?', self::RUN, null], [$question?->question, $question?->run, $question?->pullRequestHead]);
    }

    public function testAParkedTaskGivesItsChoicesAsParkedChoicesInStoredOrder(): void
    {
        $this->park('alpha', 7, '{"question":"Which one?","choices":["zeta","alpha","mid"],"recommendation":"mid"}');

        $question = new StoredParkedQuestions($this->connection)->of('alpha', 7);

        self::assertInstanceOf(ParkedQuestion::class, $question);
        self::assertSame(['zeta', 'alpha', 'mid'], array_map(static fn (ParkedChoice $choice): string => $choice->text, $question->choices));
    }

    public function testATaskThatIsNotParkedGivesNoQuestion(): void
    {
        $this->park('alpha', 7, '{"question":"Keep the old flag?","choices":["a","b"],"recommendation":"a"}');

        $questions = new StoredParkedQuestions($this->connection);

        self::assertSame([null, null], [$questions->of('alpha', 8), $questions->of('beta', 7)]);
    }

    public function testARowWhoseShortestHandBackIsExactlyAtTheLimitGivesItsQuestion(): void
    {
        $room = BuildQuestion::MAX_BYTES - strlen((string) json_encode(['question' => '', 'choices' => ['a', 'b'], 'recommendation' => 'a']));
        $question = str_repeat('"', intdiv($room, 2)).str_repeat('q', $room % 2);
        $handBack = (string) json_encode(['question' => $question, 'choices' => ['a', 'b'], 'recommendation' => 'a']);
        $this->park('alpha', 7, $handBack);

        self::assertSame([BuildQuestion::MAX_BYTES, $question], [strlen($handBack), new StoredParkedQuestions($this->connection)->of('alpha', 7)?->question]);
    }

    public function testTheTasksParkedInAProjectComeLowestFirstAndNoneOfAnotherProject(): void
    {
        foreach ([['alpha', 12], ['beta', 3], ['alpha', 4]] as [$project, $task]) {
            $this->park($project, $task, '{"question":"Keep?","choices":["a","b"],"recommendation":"a"}');
        }

        self::assertEquals([new ParkedTask(4), new ParkedTask(12)], new StoredParkedQuestions($this->connection)->tasksOf('alpha'));
    }

    public function testTheHeadsParkedInAProjectComeInOneQueryWhateverTheNumberOfParkedTasks(): void
    {
        $logger = new class extends AbstractLogger {
            public int $queries = 0;

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    ++$this->queries;
                }
            }
        };
        $configuration = new Configuration()->setTypeProvider(new TypeRegistry(['utc_datetime_immutable' => UtcDateTimeImmutableType::class]))->setMiddlewares([new Middleware($logger)]);
        $counted = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);

        foreach ($this->connection->createSchemaManager()->introspectTables() as $table) {
            $counted->createSchemaManager()->createTable($table);
        }

        foreach ([7, 8, 9] as $task) {
            $head = new PullRequestHead(new ChangeId('https://github.com/acme/widgets/pull/'.$task), new CommitId(self::HEAD));
            $counted->insert(ParkedTaskRecord::TABLE, new ParkedTaskRecord('alpha', $task, BuildQuestion::fromHandedBack('{"question":"Keep?","choices":["a","b"],"recommendation":"a"}'), new DateTimeImmutable('2026-11-20 10:00:00'), self::RUN, $head)->row(), ParkedTaskRecord::rowTypes());
        }

        $logger->queries = 0;
        $heads = new StoredParkedQuestions($counted)->headsOf('alpha');

        self::assertSame([3, 1], [count($heads), $logger->queries]);
    }

    public function testARowWithoutAHeadOrOutsideTheShapeNamesNoHeadAndAnotherProjectsRowIsLeftOut(): void
    {
        $this->parkOnTheHead();
        $this->park('alpha', 8, '{"question":"Keep?","choices":["a","b"],"recommendation":"a"}');
        $this->connection->update(ParkedTaskRecord::TABLE, ['head_hash' => 'abc'], ['project' => 'alpha', 'task' => 8]);
        $this->park('beta', 9, '{"question":"Keep?","choices":["a","b"],"recommendation":"a"}');

        self::assertEquals([new PullRequestHead(new ChangeId(self::CHANGE), new CommitId(self::HEAD))], new StoredParkedQuestions($this->connection)->headsOf('alpha'));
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
        yield 'a pull request without its head' => [['change_id' => self::CHANGE]];
        yield 'a head without its pull request' => [['head_hash' => self::HEAD]];
        yield 'a pull request that is empty' => [['change_id' => ' ', 'head_hash' => self::HEAD]];
        yield 'a head that is no full commit id' => [['change_id' => self::CHANGE, 'head_hash' => 'abc123']];
        yield 'a head in capitals' => [['change_id' => self::CHANGE, 'head_hash' => strtoupper(self::HEAD)]];
    }

    /**
     * @param array<string, ?string> $broken
     */
    #[DataProvider('malformedRows')]
    public function testARowOutsideTheShapeTheParkingWritesGivesNoQuestion(array $broken): void
    {
        $this->park('alpha', 7, '{"question":"Keep?","choices":["a","b"],"recommendation":"a"}');
        $this->connection->update(ParkedTaskRecord::TABLE, $broken, ['project' => 'alpha']);

        self::assertNull(new StoredParkedQuestions($this->connection)->of('alpha', 7));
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
        $this->store(new ParkedTaskRecord($project, $task, BuildQuestion::fromHandedBack($question), new DateTimeImmutable('2026-11-20 10:00:00'), self::RUN));
    }

    private function parkOnTheHead(): void
    {
        $head = new PullRequestHead(new ChangeId(self::CHANGE), new CommitId(self::HEAD));
        $this->store(new ParkedTaskRecord('alpha', 7, BuildQuestion::fromHandedBack('{"question":"Keep?","choices":["a","b"],"recommendation":"a"}'), new DateTimeImmutable('2026-11-20 10:00:00'), self::RUN, $head));
    }

    private function store(ParkedTaskRecord $record): void
    {
        $this->connection->insert(ParkedTaskRecord::TABLE, $record->row(), ParkedTaskRecord::rowTypes());
    }
}
