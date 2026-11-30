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
#[AsCommand(name: 'intakt:lanes:fill', description: 'Queue FillBuildSlot messages for every configured build slot; queue workers then give each slot to a project by the weekly shares')]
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
            foreach ($this->projectsForThePreviousRelease($projects, $slot) as $project) {
                $this->commands->dispatch(new FillBuildSlot($slot, $project));
            }
        }

        $io->success(sprintf('Queued %d build slot(s); a queue worker gives each to the project whose next task goes first: urgent and open pull request work first, then the project furthest below its weekly share.', $this->slotCount));

        return Command::SUCCESS;
    }

    // This release's handler does not read the project and skips a slot that is no longer free without asking any project, but the previous release's fills the slot only from the project the fill names. So each slot is queued once per project that builds, so that fills still queued after a rollback reach every project that may have work; each slot starts at the next project in turn.
    /**
     * @param list<string> $projects
     *
     * @return list<string>
     */
    private function projectsForThePreviousRelease(array $projects, int $slot): array
    {
        if ([] === $projects) {
            return [''];
        }

        $first = ($slot - 1) % count($projects);

        return [...array_slice($projects, $first), ...array_slice($projects, 0, $first)];
    }
}
