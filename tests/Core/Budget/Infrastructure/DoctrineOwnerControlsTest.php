<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverride;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\OwnerHoldRecord;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineOwnerControls;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(DoctrineOwnerControls::class)]
#[CoversClass(OwnerHoldRecord::class)]
#[CoversClass(CeilingOverrideRecord::class)]
#[CoversClass(CeilingOverrideRefused::class)]
#[CoversClass(DoctrineHolds::class)]
#[UsesClass(CeilingOverride::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(Account::class)]
final class DoctrineOwnerControlsTest extends KernelTestCase
{
    private MockClock $clock;
    private DoctrineOwnerControls $controls;
    private DoctrineHolds $holds;

    public function testAPauseStandsUntilResume(): void
    {
        $this->controls->pause(null);
        $this->clock->sleep(30 * 86400);
        self::assertSame([SharedHold::Pause], $this->holds->sharedInEffect());

        $this->controls->resume();
        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testAPauseWithAnExpiryEndsByItself(): void
    {
        $this->controls->pause($this->later('+1 hour'));
        $this->clock->sleep(3600);

        self::assertSame([], $this->holds->sharedInEffect());
    }

    public function testADrainStandsUntilUndrainAndTellsSinceWhen(): void
    {
        self::assertTrue($this->controls->drain());
        $since = $this->clock->now();
        $this->clock->sleep(3 * 3600);

        self::assertSame([SharedHold::Drain], $this->holds->sharedInEffect());
        self::assertEquals($since, $this->controls->drainedSince());
        $this->controls->undrain();
        self::assertSame([], $this->holds->sharedInEffect());
        self::assertNull($this->controls->drainedSince());
    }

    public function testASecondDrainSaysItStartedNothing(): void
    {
        self::assertTrue($this->controls->drain());
        self::assertFalse($this->controls->drain());
    }

    public function testResumeLeavesADrainStanding(): void
    {
        $this->controls->pause(null);
        self::assertTrue($this->controls->drain());
        $this->controls->resume();

        self::assertSame([SharedHold::Drain], $this->holds->sharedInEffect());
    }

    public function testAnOverrideHoldsForItsAccountAndWindowUntilItExpires(): void
    {
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+2 hours')));

        self::assertSame(95.0, $this->controls->of($this->claude('main'), UsageWindow::FiveHour));
        self::assertNull($this->controls->of($this->claude('main'), UsageWindow::Weekly));
        self::assertNull($this->controls->of($this->claude('team'), UsageWindow::FiveHour));
        $this->clock->sleep(2 * 3600);
        self::assertNull($this->controls->of($this->claude('main'), UsageWindow::FiveHour));
    }

    public function testTheNewestOverrideOfAWindowWins(): void
    {
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::Weekly, 95.0, $this->later('+2 hours')));
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::Weekly, 80.0, $this->later('+1 hour')));

        self::assertSame(80.0, $this->controls->of($this->claude('main'), UsageWindow::Weekly));
    }

    public function testAnOverrideEndsTheBudgetBackOffPlacedBeforeItForGood(): void
    {
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+10 hours'));
        $this->clock->sleep(60);
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+1 hour')));
        self::assertSame([], $this->holds->sharedInEffect());

        $this->clock->sleep(2 * 3600);
        self::assertNotContains(SharedHold::BudgetBackOff, $this->holds->sharedInEffect());
    }

    public function testAnOverrideKeepsAFailureBackOff(): void
    {
        $this->holds->hold(SharedHold::FailureBackOff, $this->later('+10 hours'));
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+10 hours'));
        $this->clock->sleep(60);
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+1 hour')));

        self::assertSame([SharedHold::FailureBackOff], $this->holds->sharedInEffect());
    }

    public function testABudgetBackOffPlacedAfterTheOverrideHolds(): void
    {
        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->later('+1 hour')));
        $this->clock->sleep(60);
        $this->holds->hold(SharedHold::BudgetBackOff, $this->later('+1 hour'));

        self::assertSame([SharedHold::BudgetBackOff], $this->holds->sharedInEffect());
    }

    public function testAPercentOutsideTheScaleIsRefused(): void
    {
        $this->expectException(CeilingOverrideRefused::class);

        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 100.5, $this->later('+1 hour')));
    }

    public function testAZeroPercentIsRefused(): void
    {
        $this->expectException(CeilingOverrideRefused::class);

        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 0.0, $this->later('+1 hour')));
    }

    public function testAnExpiryThatHasPassedIsRefused(): void
    {
        $this->expectException(CeilingOverrideRefused::class);

        $this->controls->overrideCeiling(new CeilingOverride($this->claude('main'), UsageWindow::FiveHour, 95.0, $this->clock->now()));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-12-08 08:00:00 UTC');
        $this->controls = new DoctrineOwnerControls($entities, $this->clock);
        $this->holds = new DoctrineHolds($entities, $this->clock);
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function later(string $modifier): DateTimeImmutable
    {
        return $this->clock->now()->modify($modifier);
    }
}
