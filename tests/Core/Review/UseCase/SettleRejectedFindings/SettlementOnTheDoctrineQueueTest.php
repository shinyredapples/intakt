<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\SettleRejectedFindings;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\JudgedFinding;
use Intakt\Core\Review\Contract\Judgement;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\UseCase\JudgeRound\JudgedRounds;
use Intakt\Core\Review\UseCase\JudgeRound\JudgeRound;
use Intakt\Core\Review\UseCase\JudgeRound\JudgeRoundHandler;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\RejectedFindings;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\SettleRejectedFinding;
use Intakt\Tests\Core\Review\UseCase\JudgeRound\ScriptedJudgement;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use Doctrine\DBAL\Connection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as QueueConnection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

// On the application's Doctrine queue, because only there the settle message is a row of the judging's transaction that a failure takes back with the judgement.
#[Group('persistence')]
#[CoversClass(RejectedFindings::class)]
#[CoversClass(JudgedRounds::class)]
#[UsesClass(JudgeRoundHandler::class)]
#[UsesClass(JudgeRound::class)]
#[UsesClass(SettleRejectedFinding::class)]
final class SettlementOnTheDoctrineQueueTest extends KernelTestCase
{
    private const string TRANSPORT_DSN = 'MESSENGER_TRANSPORT_DSN';
    private const string REFUSING_TABLE = 'settlements_refused';
    private const string REFUSED_ONCE = 'Kept as is.';

    private ?string $configuredDsn;
    private RoundFixture $fixture;

    // The first settlement is inserted into the queue table before the database refuses the second, so the rollback has to take back a row Doctrine really wrote.
    public function testAnInsertTheDatabaseRefusesInTheJudgingRollsBackTheJudgementAndEarlierSettlementsAndTheRedeliveredRoundQueuesEachOnce(): void
    {
        $round = $this->roundReportingTwoP3s();
        $judge = $this->fixture->judgeSettlingOn(new ScriptedJudgement(new Judgement([
            new JudgedFinding('F1', Mark::Reject, null, 'On purpose.'),
            new JudgedFinding('F2', Mark::Reject, null, self::REFUSED_ONCE),
        ])), $this->queueRefusingOnce());

        try {
            $judge(new JudgeRound($round));
            self::fail('The refused insert must propagate.');
        } catch (TransportException $refused) {
            self::assertStringContainsString(self::REFUSING_TABLE, $refused->getMessage());
        }

        $afterFailure = [$this->settleReasons(), $this->judgeDoneCount()];
        $judge(new JudgeRound($round));

        self::assertSame([[[], 0], [['On purpose.', self::REFUSED_ONCE], 1]], [$afterFailure, [$this->settleReasons(), $this->judgeDoneCount()]]);
    }

    protected function setUp(): void
    {
        $configured = $_ENV[self::TRANSPORT_DSN] ?? null;
        $this->configuredDsn = is_string($configured) ? $configured : null;
        $_ENV[self::TRANSPORT_DSN] = 'doctrine://default';

        $this->fixture = new RoundFixture(self::getContainer());
        $this->queue()->setup();
    }

    protected function tearDown(): void
    {
        if (null === $this->configuredDsn) {
            unset($_ENV[self::TRANSPORT_DSN]);
        } else {
            $_ENV[self::TRANSPORT_DSN] = $this->configuredDsn;
        }

        parent::tearDown();
    }

    private function roundReportingTwoP3s(): string
    {
        $first = new Finding('A', Severity::P3, 'RecordingBus.php', 3, null, 'The bus keeps every message.', FixableBy::Builder, false, null, null);
        $second = new Finding('A', Severity::P3, 'RecordingBus.php', 5, null, 'The bus never forgets.', FixableBy::Builder, false, null, null);
        $round = $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Changes, [$first, $second], [], [])]));

        return $round->id()->toRfc4122();
    }

    // The application's command bus, except that the first send of the second settlement goes to a Doctrine transport on the same database connection whose table does not exist, so the database itself refuses that insert inside the judging's transaction.
    private function queueRefusingOnce(): MessageBusInterface
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        assert($connection instanceof Connection);
        $refusing = new DoctrineTransport(new QueueConnection(['table_name' => self::REFUSING_TABLE, 'auto_setup' => false], $connection), new PhpSerializer());

        return new class(self::getContainer()->get('command.bus'), $refusing, self::REFUSED_ONCE) implements MessageBusInterface {
            private bool $refused = false;

            public function __construct(private readonly MessageBusInterface $commands, private readonly DoctrineTransport $refusing, private readonly string $reason)
            {
            }

            #[Override]
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if (!$this->refused && $message instanceof SettleRejectedFinding && $this->reason === $message->reason) {
                    $this->refused = true;

                    return $this->refusing->send(new Envelope($message, $stamps));
                }

                return $this->commands->dispatch($message, $stamps);
            }
        };
    }

    /**
     * @return list<string>
     */
    private function settleReasons(): array
    {
        $reasons = [];
        foreach ($this->queue()->all() as $queued) {
            $message = $queued->getMessage();

            if ($message instanceof SettleRejectedFinding) {
                $reasons[] = $message->reason;
            }
        }

        return $reasons;
    }

    private function judgeDoneCount(): int
    {
        return count(array_filter($this->fixture->ledgerKinds(), static fn (LedgerEventKind $kind): bool => LedgerEventKind::JudgeDone === $kind));
    }

    private function queue(): DoctrineTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof DoctrineTransport);

        return $transport;
    }
}
