<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverrides;
use Intakt\Core\Budget\Contract\DeployDrain;
use Intakt\Core\Budget\Contract\Holds;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\UseCase\Drain\DrainCommand;
use Intakt\Core\Budget\UseCase\OverrideCeiling\OverrideCeilingCommand;
use Intakt\Core\Budget\UseCase\Pause\PauseCommand;
use Intakt\Core\Budget\UseCase\Resume\ResumeCommand;
use Intakt\Core\Budget\UseCase\Undrain\UndrainCommand;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

// Through the kernel, because the owner's commands and the workers share nothing but the database.
#[Group('persistence')]
#[CoversClass(PauseCommand::class)]
#[CoversClass(ResumeCommand::class)]
#[CoversClass(UndrainCommand::class)]
#[CoversClass(DrainCommand::class)]
#[CoversClass(OverrideCeilingCommand::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(DeployDrain::class)]
final class OwnerControlsTest extends KernelTestCase
{
    public function testPauseHoldsNewWorkAndResumeEndsIt(): void
    {
        self::assertSame(Command::SUCCESS, $this->execute('intakt:pause'));
        self::assertSame([SharedHold::Pause], $this->standing());

        self::assertSame(Command::SUCCESS, $this->execute('intakt:resume'));
        self::assertSame([], $this->standing());
    }

    public function testADrainWithoutWaitStandsUntilUndrain(): void
    {
        self::assertSame(Command::SUCCESS, $this->execute('intakt:drain'));
        self::assertSame([SharedHold::Drain], $this->standing());

        self::assertSame(Command::SUCCESS, $this->execute('intakt:undrain'));
        self::assertSame([], $this->standing());
    }

    public function testADrainedDeployRunsItsCommandWhileDrainedAndEndsItsDrainAfterIt(): void
    {
        $status = $this->execute('intakt:drain', ['--wait' => true, 'program' => [PHP_BINARY, '-r', 'exit(4);']]);

        self::assertSame(4, $status);
        self::assertSame([], $this->standing());
    }

    public function testUndrainWhileADeployRunsSaysItsDrainStays(): void
    {
        $controls = self::getContainer()->get(OwnerControls::class);
        self::assertInstanceOf(OwnerControls::class, $controls);
        $deploy = $controls->drainForDeploy(60);
        self::assertInstanceOf(DeployDrain::class, $deploy);
        $application = new Application(self::$kernel ?? self::bootKernel());
        $undrain = new CommandTester($application->find('intakt:undrain'));

        self::assertSame(Command::SUCCESS, $undrain->execute([]));
        self::assertStringContainsString('A deploy still runs under its own drain', $undrain->getDisplay());
        self::assertSame([SharedHold::Drain], $this->standing());
        $controls->endDeploy($deploy);
    }

    public function testAPauseWithAnExpiryInThePastIsRefused(): void
    {
        self::assertSame(Command::FAILURE, $this->execute('intakt:pause', ['--until' => '2020-01-01T00:00']));
        self::assertSame([], $this->standing());
    }

    public function testAnOverrideNamingAnUnknownWindowIsRefused(): void
    {
        self::assertSame(Command::FAILURE, $this->execute('intakt:budget:override', ['account' => 'claude_code', 'window' => 'daily', 'percent' => '95', 'until' => '2099-01-01T00:00']));
    }

    public function testAnOverrideIsPlacedForAnAccountAndWindow(): void
    {
        self::assertSame(Command::SUCCESS, $this->execute('intakt:budget:override', ['account' => 'claude_code.team', 'window' => 'five-hour', 'percent' => '95', 'until' => '2099-01-01T00:00']));
        $overrides = self::getContainer()->get(CeilingOverrides::class);
        self::assertInstanceOf(CeilingOverrides::class, $overrides);

        self::assertSame(95.0, $overrides->of(new Account(Provider::ClaudeCode, 'team'), UsageWindow::FiveHour));
        self::assertNull($overrides->of(new Account(Provider::ClaudeCode, 'team'), UsageWindow::Weekly));
    }

    public function testAnOverrideOutsideTheScaleIsRefused(): void
    {
        self::assertSame(Command::FAILURE, $this->execute('intakt:budget:override', ['account' => 'claude_code', 'window' => 'weekly', 'percent' => '120', 'until' => '2099-01-01T00:00']));
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(string $name, array $input = []): int
    {
        $application = new Application(self::$kernel ?? self::bootKernel());

        return new CommandTester($application->find($name))->execute($input);
    }

    /**
     * @return list<SharedHold>
     */
    private function standing(): array
    {
        $holds = self::getContainer()->get(Holds::class);
        self::assertInstanceOf(Holds::class, $holds);

        return $holds->sharedInEffect();
    }
}
