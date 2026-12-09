<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\OverrideCeiling;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\CeilingOverrideAccountTooLong;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingCommand;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingInput;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideNotUnderstood;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('persistence')]
#[CoversClass(OverrideCeilingCommand::class)]
#[CoversClass(OverrideCeilingInput::class)]
#[CoversClass(OverrideNotUnderstood::class)]
#[UsesClass(DoctrineCeilingOverrides::class)]
#[UsesClass(CeilingOverrideRecord::class)]
#[UsesClass(CeilingOverrideAccountTooLong::class)]
#[UsesClass(Account::class)]
#[UsesClass(UsageWindow::class)]
final class OverrideCeilingCommandTest extends KernelTestCase
{
    private const string NOW = '2026-12-08T10:00:00Z';

    private EntityManagerInterface $entities;

    public function testTheCommandRecordsTheCeilingOfTheAccountsWindowUntilItsUtcExpiry(): void
    {
        $override = $this->override('claude_code.main', 'five-hour', '95', '2026-12-09T08:00:00Z');

        $override->assertCommandIsSuccessful();
        self::assertStringContainsString('Recorded a five-hour ceiling of 95% for claude_code.main until 2026-12-09 08:00:00 UTC', $this->flat($override));
        self::assertSame([[
            'provider' => 'claude_code',
            'account' => 'main',
            'usage_window' => 'five-hour',
            'ceiling' => 95.0,
            'until' => '2026-12-09 08:00:00',
            'placed_at' => '2026-12-08 10:00:00',
        ]], $this->storedRows());
    }

    public function testTheCommandTakesAFractionalCeilingOfTheWeeklyWindow(): void
    {
        $this->override('codex.spare', 'weekly', '92.5', '2026-12-08T10:00:01Z')->assertCommandIsSuccessful();

        self::assertSame(['weekly' => 92.5], new DoctrineCeilingOverrides($this->entities)->activeFor(new Account(Provider::Codex, 'spare'), new DateTimeImmutable('2026-12-08T10:00:00Z')));
    }

    #[TestWith(['main'], 'no provider')]
    #[TestWith(['nobody.main'], 'an unknown provider')]
    #[TestWith(['claude_code.Main'], 'a name outside the pattern')]
    #[TestWith(['claude_code.'], 'an empty name')]
    public function testTheCommandRefusesAnAccountThatIsNoProviderAndNameAndStoresNothing(string $account): void
    {
        $this->assertRefused($this->override($account, 'five-hour', '95', '2026-12-09T08:00:00Z'), 'an account is written as provider.name');
    }

    public function testTheCommandRefusesAnUnknownWindowAndStoresNothing(): void
    {
        $this->assertRefused($this->override('claude_code.main', 'daily', '95', '2026-12-09T08:00:00Z'), 'a window is one of five-hour, weekly');
    }

    public function testTheCommandPrintsARefusedValueAsTypedWithoutEscapes(): void
    {
        $this->assertRefused($this->override('claude_code.main', '<info>daily</info>', '95', '2026-12-09T08:00:00Z'), '"<info>daily</info>" is not understood');
    }

    #[TestWith(['0.99'], 'below one')]
    #[TestWith(['100.01'], 'above a hundred')]
    #[TestWith(['0.99999999999999999999'], 'below one by less than a float tells apart')]
    #[TestWith(['100.00000000000000000001'], 'above a hundred by less than a float tells apart')]
    #[TestWith(['92.123'], 'three decimals')]
    #[TestWith(['100.000'], 'a hundred with three decimals')]
    #[TestWith(['0'], 'zero')]
    #[TestWith(['-5'], 'negative')]
    #[TestWith(['1e2'], 'an exponent')]
    #[TestWith([' 95'], 'leading space')]
    #[TestWith(['NAN'], 'not a number')]
    #[TestWith(['INF'], 'infinite')]
    #[TestWith(['ninety'], 'words')]
    public function testTheCommandRefusesACeilingThatIsNoPercentFromOneToAHundredAndStoresNothing(string $ceiling): void
    {
        $this->assertRefused($this->override('claude_code.main', 'five-hour', $ceiling, '2026-12-09T08:00:00Z'), 'a ceiling is a percent from 1 to 100 with at most two decimals');
    }

    #[TestWith(['1'], 'one')]
    #[TestWith(['100'], 'a hundred')]
    #[TestWith(['100.00'], 'a hundred with zero decimals')]
    #[TestWith(['92.25'], 'two decimals')]
    public function testTheCommandTakesACeilingFromOneToAHundredWithAtMostTwoDecimals(string $ceiling): void
    {
        $this->override('claude_code.main', 'five-hour', $ceiling, '2026-12-09T08:00:00Z')->assertCommandIsSuccessful();

        self::assertSame([(float) $ceiling], array_column($this->storedRows(), 'ceiling'));
    }

    #[TestWith(['tomorrow'], 'words')]
    #[TestWith(['+2 hours'], 'a span')]
    #[TestWith(['2026-12-09T08:00Z'], 'no seconds')]
    #[TestWith(['2026-12-09 08:00:00Z'], 'no T')]
    #[TestWith(['2026-12-09T08:00:00'], 'no zone')]
    #[TestWith(['2026-12-09T08:00:00+00:00'], 'an offset')]
    #[TestWith(['2026-12-09T08:00:00+02:00'], 'another offset')]
    #[TestWith(['2027-02-30T08:00:00Z'], 'February 30')]
    #[TestWith(['2026-13-01T08:00:00Z'], 'month 13')]
    #[TestWith(['2026-12-09T24:00:00Z'], 'hour 24')]
    #[TestWith(['2026-12-09T08:60:00Z'], 'minute 60')]
    #[TestWith(['+10000-01-01T00:00:00Z'], 'past the year 9999')]
    #[TestWith(["2026-12-09T08:00:00Z\n"], 'a trailing newline')]
    public function testTheCommandRefusesAnExpiryThatIsNoUtcTimeAndStoresNothing(string $until): void
    {
        $this->assertRefused($this->override('claude_code.main', 'five-hour', '95', $until), 'give the expiry as a UTC time such as 2026-12-09T08:00:00Z');
    }

    #[TestWith(['2026-12-08T10:00:00Z'], 'now')]
    #[TestWith(['2026-12-08T09:59:59Z'], 'a second ago')]
    public function testTheCommandRefusesAnExpiryThatIsNotAheadOfNowAndStoresNothing(string $until): void
    {
        $this->assertRefused($this->override('claude_code.main', 'five-hour', '95', $until), 'not ahead of now');
    }

    public function testTheCommandTakesTheLastExpiryTheDatabaseCanStore(): void
    {
        $this->override('claude_code.main', 'five-hour', '95', '9999-12-31T23:59:59Z')->assertCommandIsSuccessful();

        self::assertSame(['9999-12-31 23:59:59'], array_column($this->storedRows(), 'until'));
    }

    public function testTheCommandStoresAnAccountNameOfTwoHundredFiftyFiveCharacters(): void
    {
        $name = 'a'.str_repeat('b', 254);

        $this->override('claude_code.'.$name, 'five-hour', '95', '2026-12-09T08:00:00Z')->assertCommandIsSuccessful();

        self::assertSame([$name], array_column($this->storedRows(), 'account'));
    }

    public function testTheCommandRefusesAnAccountNameOfTwoHundredFiftySixCharactersAndStoresNothing(): void
    {
        $this->assertRefused($this->override('claude_code.a'.str_repeat('b', 255), 'five-hour', '95', '2026-12-09T08:00:00Z'), 'longer than 255 characters');
    }

    protected function setUp(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $clock->pinAt(self::NOW);
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
    }

    // Variadic, so each call reads like the command line it stands for: account, window, ceiling, until.
    private function override(string ...$arguments): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester(new Application($kernel)->find('intakt:budget:override'));
        $tester->execute(array_combine(['account', 'window', 'ceiling', 'until'], $arguments));

        return $tester;
    }

    private function assertRefused(CommandTester $override, string $reason): void
    {
        self::assertSame(Command::FAILURE, $override->getStatusCode());
        self::assertStringContainsString($reason, $this->flat($override));
        self::assertStringContainsString('nothing was recorded', $this->flat($override));
        self::assertSame([], $this->storedRows());
    }

    // SymfonyStyle wraps its blocks, so the display is read as one line.
    private function flat(CommandTester $tester): string
    {
        return preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function storedRows(): array
    {
        $rows = $this->entities->getConnection()->fetchAllAssociative('SELECT provider, account, usage_window, ceiling, until, placed_at FROM budget_ceiling_override ORDER BY position');

        return array_map(static function (array $row): array {
            self::assertIsNumeric($row['ceiling']);

            return array_replace($row, ['ceiling' => (float) $row['ceiling']]);
        }, $rows);
    }
}
