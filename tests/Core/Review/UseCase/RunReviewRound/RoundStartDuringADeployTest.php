<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Budget\Infrastructure\DeployRoundGate;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRoundHandler;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

#[CoversClass(RunReviewRoundHandler::class)]
#[UsesClass(DeployRoundGate::class)]
#[UsesClass(StartRefused::class)]
#[UsesClass(StartDecision::class)]
final class RoundStartDuringADeployTest extends KernelTestCase
{
    private RoundFixture $fixture;

    private string $directory;

    public function testANewRoundIsRefusedAsDrainingAndNothingIsStoredWhileADeployRunsItsCommand(): void
    {
        $gate = new DeployRoundGate($this->directory);

        try {
            $gate->whileClosed(fn (): string => $this->fixture->startHandlerOn($this->fixture->bus, $gate)($this->fixture->commandFor('feature', 1)));
            self::fail('The round opened while the deploy ran its command.');
        } catch (Throwable $refused) {
            self::assertInstanceOf(StartRefused::class, $refused);
            self::assertSame(StartDecision::Draining, $refused->decision);
        }

        self::assertSame([], $this->fixture->storedRounds());
    }

    public function testANewRoundOpensOnceTheDeployCommandHasEnded(): void
    {
        $gate = new DeployRoundGate($this->directory);
        $gate->whileClosed(static fn (): null => null);

        $this->fixture->startHandlerOn($this->fixture->bus, $gate)($this->fixture->commandFor('feature', 1));

        self::assertCount(1, $this->fixture->storedRounds());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->directory = sys_get_temp_dir().'/intakt-round-gate-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }
}
