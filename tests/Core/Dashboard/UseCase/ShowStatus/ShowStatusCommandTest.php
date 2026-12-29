<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase\ShowStatus;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Dashboard\Infrastructure\MessageQueues;
use Intakt\Core\Dashboard\UseCase\ShowStatus\OverdueGreenHeads;
use Intakt\Core\Dashboard\UseCase\ShowStatus\ProjectStatuses;
use Intakt\Core\Dashboard\UseCase\ShowStatus\ShowStatusCommand;
use Intakt\Core\Dashboard\UseCase\ShowStatus\StatusFormat;
use Intakt\Core\Dashboard\UseCase\ShowStatus\StatusReadModel;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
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
use Intakt\Core\Watcher\Infrastructure\StoredGreenHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Uid\Uuid;

// Through the kernel and the Doctrine ledger, because the evidence of the status is this command on a running install.
#[Group('persistence')]
#[CoversClass(ShowStatusCommand::class)]
#[CoversClass(StatusFormat::class)]
#[UsesClass(StatusReadModel::class)]
#[UsesClass(ProjectStatuses::class)]
#[UsesClass(MessageQueues::class)]
#[UsesClass(OverdueGreenHeads::class)]
#[UsesClass(HeadCiObservations::class)]
#[UsesClass(StoredGreenHeads::class)]
final class ShowStatusCommandTest extends KernelTestCase
{
    private const string SCHEMA = __DIR__.'/../../../../../docs/user/status.schema.json';

    private const string TRANSPORT_DSN = 'MESSENGER_TRANSPORT_DSN';

    private string $configuredDsn;
    private EntityManagerInterface $entities;
    private CommandTester $command;

    public function testTheJsonStatusValidatesAgainstTheDocumentedSchema(): void
    {
        $this->command->execute(['--format' => 'json']);

        $this->command->assertCommandIsSuccessful();
        self::assertSame([], $this->schemaErrorsOf($this->command->getDisplay()));
    }

    public function testAStoppedConsumerStillYieldsAStatusWithTheMessageWaiting(): void
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(DoctrineTransport::class, $queue);
        $queue->send(new Envelope(new stdClass()));

        $this->command->execute(['--format' => 'json']);

        $this->command->assertCommandIsSuccessful();
        self::assertSame([], $this->schemaErrorsOf($this->command->getDisplay()));
        self::assertStringContainsString('"queues":[{"name":"async","messages":1}', $this->command->getDisplay());
    }

    public function testJsonIsTheFormatWhenNoneIsGiven(): void
    {
        $this->command->execute([]);

        $this->command->assertCommandIsSuccessful();
        self::assertSame([], $this->schemaErrorsOf($this->command->getDisplay()));
    }

    public function testAnUnknownFormatIsRefused(): void
    {
        $this->expectException(InvalidOptionException::class);

        $this->command->execute(['--format' => 'yaml']);
    }

    public function testTheStatusIsOneLineOfJson(): void
    {
        $this->command->execute(['--format' => 'json']);

        self::assertSame(1, substr_count($this->command->getDisplay(), PHP_EOL));
        self::assertStringEndsWith('}'.PHP_EOL, $this->command->getDisplay());
    }

    // The evidence of #5434, because the issue asks to see the overdue head, its wait reason and its removal in this command under a controlled clock.
    public function testAnOverdueGreenHeadIsPrintedWithItsWaitReasonUntilItsVerdictIsPublished(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        // Overdue throughout, so the project stays in the status and only the published head can be what left the list.
        $clock->pinAt('2026-11-02T09:00:00+00:00');
        $this->greenHead($clock, '6');
        $waiting = ['change' => '6', 'head' => SampleIdentity::HEAD, 'green_since' => '2026-11-02T09:00:00+00:00', 'reason' => 'waiting_to_start'];
        $clock->pinAt('2026-11-02T10:00:00+00:00');
        $open = $this->greenHead($clock, '7');

        $clock->sleep(20 * 60 - 1);
        self::assertSame([$waiting], $this->overdueGreenHeads());

        $clock->sleep(1);
        $overdue = ['change' => '7', 'head' => SampleIdentity::HEAD, 'green_since' => '2026-11-02T10:00:00+00:00'];
        self::assertSame([$waiting, [...$overdue, 'reason' => 'waiting_to_start']], $this->overdueGreenHeads());

        $round = new ReviewRound(Uuid::v7(), new ReviewTarget(new ReviewSubject('alpha', __DIR__, 'Add the thing.', 'diff --git a/a b/a'), SampleIdentity::any()), new ChangeRound('7', 1, null));
        $this->entities->persist($round);
        $this->entities->persist(new StartedRound('alpha', $open, $round->id()->toRfc4122()));
        $this->entities->flush();
        self::assertSame([$waiting, [...$overdue, 'reason' => 'queued']], $this->overdueGreenHeads());

        $round->recordPublication($clock->now(), HeadStatus::Success, OwnerFindings::None);
        $this->entities->flush();
        self::assertSame([$waiting], $this->overdueGreenHeads());
    }

    protected function setUp(): void
    {
        $configured = $_ENV[self::TRANSPORT_DSN] ?? '';
        $this->configuredDsn = is_string($configured) ? $configured : '';
        $_ENV[self::TRANSPORT_DSN] = 'doctrine://default';

        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(DoctrineTransport::class, $queue);
        $queue->setup();
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $this->command = new CommandTester(new Application($kernel)->find('intakt:status'));
    }

    protected function tearDown(): void
    {
        $_ENV[self::TRANSPORT_DSN] = $this->configuredDsn;

        parent::tearDown();
    }

    // Handed to Intakt, because the test's project has no mode, and a live project publishes only the verdicts of pull requests handed to it.
    private function greenHead(PinnableClock $clock, string $change): OpenChange
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, json_encode(['project' => 'alpha', 'change' => $change, 'head' => SampleIdentity::HEAD], JSON_THROW_ON_ERROR)))->succeeded());
        $open = new OpenChange(new ChangeId($change), new CommitId(SampleIdentity::HEAD), $clock->now());
        $this->entities->persist(new SeenChange('alpha', $change, $open));
        $this->entities->flush();
        new HeadCiObservations($this->entities, $clock)->observe('alpha', new HeadDecision($open, HeadAdmission::Green));

        return $open;
    }

    /**
     * @return list<array<string, string>>
     */
    private function overdueGreenHeads(): array
    {
        $this->command->execute(['--format' => 'json']);
        $printed = $this->command->getDisplay();
        self::assertSame([], $this->schemaErrorsOf($printed));

        /** @var array{projects: list<array{name: string, overdue_green_heads: list<array<string, string>>}>} $status */
        $status = json_decode($printed, true, flags: JSON_THROW_ON_ERROR);

        $overdue = array_column($status['projects'], 'overdue_green_heads', 'name');
        self::assertArrayHasKey('alpha', $overdue);

        return $overdue['alpha'];
    }

    /**
     * @return list<string>
     */
    private function schemaErrorsOf(string $json): array
    {
        $document = json_decode($json, flags: JSON_THROW_ON_ERROR);
        $validator = new Validator();
        $validator->validate($document, (object) ['$ref' => 'file://'.realpath(self::SCHEMA)]);

        /** @var list<array{property: string, message: string}> $errors */
        $errors = $validator->getErrors();

        return array_map(static fn (array $error): string => $error['property'].': '.$error['message'], $errors);
    }
}
