<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\WeeklyBuildShares;
use Intakt\Core\Budget\Contract\WeeklyUseMeter;
use Intakt\Core\Budget\Contract\WeeklyUseStart;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\Decisions;
use Intakt\Core\Build\UseCase\BuildTask\WeeklyShareOfBuild;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

#[CoversClass(WeeklyShareOfBuild::class)]
#[UsesClass(WeeklyUseStart::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(Usage::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(BuildJob::class)]
#[UsesClass(BuildBrief::class)]
#[UsesClass(Decisions::class)]
#[UsesClass(BuildJobOutcome::class)]
final class WeeklyShareOfBuildTest extends TestCase
{
    /** @var list<array{string, float}> */
    private array $recorded = [];

    private ?ConnectionLost $failure = null;

    private BufferingLogger $logger;

    #[DataProvider('verdictsOfAJobThatRanTheCli')]
    public function testAJobThatRanTheCliRecordsItsShareWhateverItsVerdict(BuildVerdict $verdict): void
    {
        $this->recordAJobThatEnded($verdict);

        self::assertSame([['claude_code.team', 0.05]], $this->recorded);
    }

    public function testAJobWithoutAGatewayPassRecordsNoShareBecauseItsCliNeverRan(): void
    {
        $this->recordAJobThatEnded(BuildVerdict::NoGatewayPass);

        self::assertSame([], $this->recorded);
    }

    public function testAShareTheDatabaseRefusesIsLoggedAndDoesNotFailTheBuild(): void
    {
        $this->failure = new ConnectionLost(new class('gone') extends AbstractException {}, null);

        $this->recordAJobThatEnded(BuildVerdict::Built);

        self::assertSame([], $this->recorded);
        self::assertSame([['error', 'The weekly share of a build on {account} was not recorded.', 'claude_code.team']], $this->logged());
    }

    public function testAJobWithoutALoginHasNoAccountToMeasure(): void
    {
        $shares = $this->measuring(0.05);

        self::assertNull($shares->startOf($this->job(null)));
    }

    /**
     * @return iterable<string, array{BuildVerdict}>
     */
    public static function verdictsOfAJobThatRanTheCli(): iterable
    {
        foreach (BuildVerdict::cases() as $verdict) {
            if (BuildVerdict::NoGatewayPass !== $verdict) {
                yield $verdict->value => [$verdict];
            }
        }
    }

    protected function setUp(): void
    {
        $this->logger = new BufferingLogger();
    }

    private function recordAJobThatEnded(BuildVerdict $verdict): void
    {
        $shares = $this->measuring(0.05);
        $start = $shares->startOf($this->job(new AccountLogin(new Account(Provider::ClaudeCode, 'team'), 'dummy')));

        $shares->record($start, new BuildJobOutcome($verdict));
    }

    private function measuring(float $share): WeeklyShareOfBuild
    {
        $now = new DateTimeImmutable('2026-12-08T10:00:00Z');
        $meter = self::createStub(WeeklyUseMeter::class);
        $meter->method('startOf')->willReturnCallback(static fn (Account $account): WeeklyUseStart => new WeeklyUseStart($account, $now, new WindowUse(new Usage(20.0, null), $now, 0)));
        $meter->method('shareSince')->willReturn($share);
        $samples = self::createStub(WeeklyBuildShares::class);
        $samples->method('record')->willReturnCallback(function (Account $account, float $share): void {
            if ($this->failure instanceof ConnectionLost) {
                throw $this->failure;
            }

            $this->recorded[] = [$account->key(), $share];
        });

        return new WeeklyShareOfBuild($meter, $samples, self::createStub(ManagerRegistry::class), $this->logger);
    }

    private function job(?AccountLogin $login): BuildJob
    {
        return new BuildJob('alpha', '/clone', 'feat/task', new BuildBrief('x', new Decisions(), null), Tier::Standard, 'intakt-job-alpha:1', login: $login);
    }

    /**
     * @return list<array{mixed, mixed, mixed}>
     */
    private function logged(): array
    {
        // Taken out of the logger, because it prints what is left in it when it is destroyed.
        $logged = [];
        foreach ($this->logger->cleanLogs() as $record) {
            self::assertIsArray($record);
            self::assertIsArray($record[2] ?? null);
            $logged[] = [$record[0] ?? null, $record[1] ?? null, $record[2]['account'] ?? null];
        }

        return $logged;
    }
}
