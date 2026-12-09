<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeState;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\UseCase\RunProbe\ProbeRun;
use Intakt\Plugin\LocalGitForge\UseCase\RunProbe\RunProbeHandler;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[CoversClass(RunProbe::class)]
#[UsesClass(RunProbeHandler::class)]
#[UsesClass(ProbeRun::class)]
final class ProbeQueryOnTheBusTest extends KernelTestCase
{
    // A spent budget answers before any snapshot, so the bus's own wiring is what this checks, not a boot.
    public function testTheQueryBusAnswersAProbeWithItsOutcome(): void
    {
        $queries = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $queries);
        $at = new BootAt('alpha', new ChangeSource('/nonexistent', 'main'), new CommitId(str_repeat('a', 40)), 'intakt-boot');

        $outcome = $queries->dispatch(new RunProbe($at, $at->commit, new ProbeFile('Check.php', "<?php\n"), new ProbeBudget(0, 300)))->last(HandledStamp::class)?->getResult();

        self::assertInstanceOf(ProbeOutcome::class, $outcome);
        self::assertSame(ProbeState::OutOfBudget, $outcome->state);
    }
}
