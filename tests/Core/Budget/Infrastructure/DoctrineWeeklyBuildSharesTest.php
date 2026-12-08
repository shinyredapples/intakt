<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\WeeklyShareOutOfRange;
use Intakt\Core\Budget\Domain\WeeklyBuildShareRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineWeeklyBuildShares;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(DoctrineWeeklyBuildShares::class)]
#[CoversClass(WeeklyBuildShareRecord::class)]
#[CoversClass(WeeklyShareOutOfRange::class)]
#[UsesClass(Account::class)]
final class DoctrineWeeklyBuildSharesTest extends KernelTestCase
{
    private EntityManagerInterface $entities;
    private DoctrineWeeklyBuildShares $shares;

    public function testAnOddNumberOfSharesHasTheMiddleShareAsItsMedian(): void
    {
        $this->recordAll($this->claude('main'), 0.09, 0.01, 0.05);

        self::assertSame(0.05, $this->freshShares()->medianShareOf($this->claude('main')));
    }

    public function testAnEvenNumberOfSharesHasTheMeanOfTheMiddlePairAsItsMedian(): void
    {
        $this->recordAll($this->claude('main'), 0.06, 0.5, 0.02, 0.01);

        self::assertEqualsWithDelta(0.04, $this->freshShares()->medianShareOf($this->claude('main')), 1e-12);
    }

    public function testASingleShareIsItsOwnMedian(): void
    {
        $this->recordAll($this->claude('main'), 0.07);

        self::assertSame(0.07, $this->freshShares()->medianShareOf($this->claude('main')));
    }

    public function testTwoBuildsThatUsedTheSameShareCountAsTwoSamples(): void
    {
        $this->recordAll($this->claude('main'), 0.02, 0.02, 0.09);

        self::assertSame(0.02, $this->freshShares()->medianShareOf($this->claude('main')));
    }

    public function testEachAccountHasTheMedianOfItsOwnSharesOnly(): void
    {
        $this->recordAll($this->claude('main'), 0.01, 0.02, 0.03);
        $this->recordAll($this->claude('spare'), 0.3, 0.4, 0.5);
        $this->recordAll(new Account(Provider::Codex, 'main'), 0.7, 0.8, 0.9);

        $shares = $this->freshShares();

        self::assertSame(0.02, $shares->medianShareOf($this->claude('main')));
        self::assertSame(0.4, $shares->medianShareOf($this->claude('spare')));
        self::assertSame(0.8, $shares->medianShareOf(new Account(Provider::Codex, 'main')));
    }

    public function testAnAccountWithoutSharesHasNoMedianWhileAnotherAccountHasSome(): void
    {
        $this->recordAll($this->claude('main'), 0.05);

        self::assertNull($this->freshShares()->medianShareOf($this->claude('spare')));
    }

    public function testABuildThatUsedNothingOfTheWeekIsASampleOfZero(): void
    {
        $this->recordAll($this->claude('main'), 0.0);

        self::assertSame(0.0, $this->freshShares()->medianShareOf($this->claude('main')));
    }

    public function testTheMedianOfTwoSharesNearTheFloatMaximumStaysFinite(): void
    {
        $this->recordAll($this->claude('main'), 1e308, 1e308);

        self::assertSame(1e308, $this->freshShares()->medianShareOf($this->claude('main')));
    }

    public function testANegativeZeroShareIsASampleOfZero(): void
    {
        $this->recordAll($this->claude('main'), -0.0);

        self::assertSame('0', (string) $this->freshShares()->medianShareOf($this->claude('main')));
    }

    // Checked on the record, because SQLite drops the sign of a stored zero and would hide a negative zero handed to the database.
    public function testANegativeZeroShareReachesTheDatabaseAsAPositiveZero(): void
    {
        $record = new WeeklyBuildShareRecord($this->claude('main'), -0.0);

        self::assertSame(INF, fdiv(1.0, $record->share));
    }

    #[DataProvider('sharesThatAreNoMeasurement')]
    public function testAShareThatIsNoMeasurementIsRefusedAndStoresNothing(float $share): void
    {
        try {
            $this->shares->record($this->claude('main'), $share);
            self::fail('The share was stored.');
        } catch (WeeklyShareOutOfRange) {
            self::assertNull($this->freshShares()->medianShareOf($this->claude('main')));
        }
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function sharesThatAreNoMeasurement(): iterable
    {
        yield 'negative' => [-0.01];
        yield 'not a number' => [NAN];
        yield 'infinite' => [INF];
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->shares = new DoctrineWeeklyBuildShares($entities);
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function recordAll(Account $account, float ...$shares): void
    {
        foreach ($shares as $share) {
            $this->shares->record($account, $share);
        }
    }

    // Read after the entity manager forgot what it stored, so the median comes from the table.
    private function freshShares(): DoctrineWeeklyBuildShares
    {
        $this->entities->clear();

        return $this->shares;
    }
}
