<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ProjectAdmission;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

// Started by hand, because a slot is not freed yet once its task is built, so a recurring fill would only hold every slot.
#[AsCommand(name: 'intakt:lanes:fill', description: 'Queue one FillBuildSlot message per configured build slot; queue workers then give each slot to a project by the weekly shares')]
final readonly class FillBuildSlotsCommand
{
    /**
     * @param array<string, int> $weeklyShares
     */
    public function __construct(
        private MessageBusInterface $commands,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slotCount,
        #[Autowire(param: LanesServices::WEEKLY_SHARES)]
        private array $weeklyShares,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $projects = new ProjectAdmission($this->weeklyShares)->projectsThatBuild();
        foreach (range(1, $this->slotCount) as $slot) {
            $this->commands->dispatch(new FillBuildSlot($slot, $this->projectForThePreviousRelease($projects, $slot)));
        }

        $io->success(sprintf('Queued %d build slot(s); a queue worker gives each to the project whose next task goes first: urgent and open pull request work first, then the project furthest below its weekly share.', $this->slotCount));

        return Command::SUCCESS;
    }

    // This release's handler does not read the project, but the previous release's fills the slot only from the project the fill names, so a fill still queued after a rollback names a project that builds, taken in turn.
    /**
     * @param list<string> $projects
     */
    private function projectForThePreviousRelease(array $projects, int $slot): string
    {
        return [] === $projects ? '' : $projects[($slot - 1) % count($projects)];
    }
}
