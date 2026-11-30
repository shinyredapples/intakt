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
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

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

    private ?string $configuredDsn;
    private RoundFixture $fixture;

    public function testASettleSendThatFailsInTheJudgingRollsTheJudgementBackAndTheRedeliveredRoundQueuesItOnce(): void
    {
        $round = $this->roundReportingAP3();
        $judge = $this->fixture->judgeSettlingOn(new ScriptedJudgement(new Judgement([new JudgedFinding('F1', Mark::Reject, null, 'On purpose.')])), $this->sendFailingOnce());

        try {
            $judge(new JudgeRound($round));
            self::fail('The failing send must propagate.');
        } catch (RuntimeException $failure) {
            self::assertSame('The queue refused the settlement.', $failure->getMessage());
        }

        $afterFailure = [$this->settleReasons(), $this->judgeDoneCount()];
        $judge(new JudgeRound($round));

        self::assertSame([[[], 0], [['On purpose.'], 1]], [$afterFailure, [$this->settleReasons(), $this->judgeDoneCount()]]);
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

    private function roundReportingAP3(): string
    {
        $finding = new Finding('A', Severity::P3, 'RecordingBus.php', 3, null, 'The bus keeps every message.', FixableBy::Builder, false, null, null);
        $round = $this->fixture->start(1);
        $this->fixture->deliver($this->fixture->bus->messages[0], new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Changes, [$finding], [], [])]));

        return $round->id()->toRfc4122();
    }

    // The application's command bus behind a first send that fails, as a refused insert into the queue table would.
    private function sendFailingOnce(): MessageBusInterface
    {
        return new class(self::getContainer()->get('command.bus')) implements MessageBusInterface {
            private bool $failed = false;

            public function __construct(private readonly MessageBusInterface $commands)
            {
            }

            #[Override]
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if (!$this->failed) {
                    $this->failed = true;

                    throw new RuntimeException('The queue refused the settlement.');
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
