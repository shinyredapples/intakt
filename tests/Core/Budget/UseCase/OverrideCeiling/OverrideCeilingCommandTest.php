<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\OverrideCeiling;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\NoCeilingOverrides;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingCommand;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingInput;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('persistence')]
#[CoversClass(OverrideCeilingCommand::class)]
#[CoversClass(CeilingStartGuard::class)]
#[UsesClass(OverrideCeilingInput::class)]
#[UsesClass(CeilingOverrideRecord::class)]
#[UsesClass(CeilingOverrideRefused::class)]
#[UsesClass(DoctrineCeilingOverrides::class)]
#[UsesClass(NoCeilingOverrides::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class OverrideCeilingCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entities;
    private MockClock $clock;
    private ReadingsInMemory $readings;
    private CommandTester $command;

    public function testTheOwnerSetsACeilingAndTheCommandReportsItsScopeAndExpiry(): void
    {
        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T09:00:00Z');

        $this->command->assertCommandIsSuccessful();
        self::assertStringContainsString('The five-hour ceiling of claude_code.main is 95% until 2026-12-08T09:00:00Z.', $this->flat());
        self::assertSame(1, $this->rows());
    }

    public function testAnExpiryWithAnOffsetIsStoredAsUtc(): void
    {
        $this->override('claude_code.main', 'weekly', '80', '2026-12-08T11:00:00+02:00');

        self::assertStringContainsString('until 2026-12-08T09:00:00Z', $this->flat());
    }

    #[DataProvider('refusedInputs')]
    public function testInputTheRuleRefusesFailsAndStoresNothing(string $account, string $window, string $ceiling, string $until, string $reason): void
    {
        $this->override($account, $window, $ceiling, $until);

        self::assertSame(Command::FAILURE, $this->command->getStatusCode());
        self::assertStringContainsString($reason, $this->flat());
        self::assertSame(0, $this->rows());
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function refusedInputs(): iterable
    {
        yield 'no provider' => ['main', 'weekly', '90', '2026-12-09T00:00:00Z', 'is not an account key'];
        yield 'unknown provider' => ['nobody.main', 'weekly', '90', '2026-12-09T00:00:00Z', 'is not an account key'];
        yield 'bad account name' => ['claude_code.Main', 'weekly', '90', '2026-12-09T00:00:00Z', 'is not an account key'];
        yield 'unknown window' => ['claude_code.main', 'daily', '90', '2026-12-09T00:00:00Z', 'is not a usage window'];
        yield 'zero percent' => ['claude_code.main', 'weekly', '0', '2026-12-09T00:00:00Z', 'is not a ceiling'];
        yield 'over one hundred' => ['claude_code.main', 'weekly', '101', '2026-12-09T00:00:00Z', 'is not a ceiling'];
        yield 'not a number' => ['claude_code.main', 'weekly', 'high', '2026-12-09T00:00:00Z', 'is not a ceiling'];
        yield 'infinite' => ['claude_code.main', 'weekly', '1e999', '2026-12-09T00:00:00Z', 'is not a ceiling'];
        yield 'malformed expiry' => ['claude_code.main', 'weekly', '90', 'tomorrow-ish', 'is not a time in the future'];
        yield 'expiry now' => ['claude_code.main', 'weekly', '90', '2026-12-08T08:00:00Z', 'is not a time in the future'];
        yield 'expiry in the past' => ['claude_code.main', 'weekly', '90', '2026-12-08T07:59:59Z', 'is not a time in the future'];
    }

    public function testAStoredOverrideChangesStartAdmissionUntilTheExactInstantItExpires(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 92.0, 10.0);
        $guard = $this->guard();
        self::assertSame(StartDecision::AtCeiling, $guard->decide($account, 0));

        $this->override('claude_code.main', 'five-hour', '95', '2026-12-08T09:00:00Z');
        self::assertSame(StartDecision::Start, $guard->decide($account, 0));

        $this->clock->sleep(3599);
        $this->read($account, 92.0, 10.0);
        self::assertSame(StartDecision::Start, $guard->decide($account, 0));
        $this->clock->sleep(1);
        $this->read($account, 92.0, 10.0);
        self::assertSame(StartDecision::AtCeiling, $guard->decide($account, 0));
    }

    public function testALowerOverrideRefusesAStartTheConfiguredCeilingWouldAdmit(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 60.0, 10.0);
        $this->override('claude_code.main', 'five-hour', '50', '2026-12-08T09:00:00Z');

        self::assertSame(StartDecision::AtCeiling, $this->guard()->decide($account, 0));
        self::assertSame(StartDecision::Start, $this->guard()->decide(new Account(Provider::ClaudeCode, 'spare'), 0));
    }

    public function testAStoredWeeklyOverrideChangesTheRoomOfAnAccountUntilItExpires(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $this->read($account, 10.0, 91.0);
        $guard = $this->guard();
        self::assertSame(UsageWindow::Weekly, $guard->roomOf($account)->atCeiling);

        $this->override('claude_code.main', 'weekly', '100', '2026-12-08T09:00:00Z');
        self::assertNull($guard->roomOf($account)->atCeiling);

        $this->clock->sleep(3600);
        $this->read($account, 10.0, 91.0);
        self::assertSame(UsageWindow::Weekly, $guard->roomOf($account)->atCeiling);
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock(new DateTimeImmutable('2026-12-08T08:00:00Z'));
        $this->readings = new ReadingsInMemory($this->clock);
        $application = new Application();
        $application->addCommand(new OverrideCeilingCommand(new DoctrineCeilingOverrides($entities, $this->clock), $this->clock));
        $this->command = new CommandTester($application->find('intakt:budget:override'));
    }

    private function override(string $account, string $window, string $ceiling, string $until): void
    {
        $this->command->execute(['account' => $account, 'window' => $window, 'ceiling' => $ceiling, 'until' => $until]);
    }

    private function guard(): CeilingStartGuard
    {
        return new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0], new DoctrineCeilingOverrides($this->entities, $this->clock));
    }

    // A week that has just begun leaves the weekly pace above the use, so only the ceilings decide.
    private function read(Account $account, float $fiveHour, float $weekly): void
    {
        $this->readings->record(new WindowReading($account, UsageWindow::FiveHour, new Usage($fiveHour, $this->clock->now()->modify('+3 hours'))));
        $this->readings->record(new WindowReading($account, UsageWindow::Weekly, new Usage($weekly, $this->clock->now()->modify('+1 day'))));
    }

    private function rows(): int
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return (int) $connection->fetchOne('SELECT COUNT(*) FROM budget_ceiling_override');
    }

    private function flat(): string
    {
        return (string) preg_replace('/\s+/', ' ', $this->command->getDisplay());
    }
}
