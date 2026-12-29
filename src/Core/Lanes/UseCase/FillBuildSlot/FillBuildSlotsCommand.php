<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Contract\LanesServices;
use Intakt\Core\Lanes\Domain\ProjectsWithAShare;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

// Started by hand, because a claimed rework builds nothing yet and keeps its slot (#4688), so a recurring fill would end with every slot held by one.
#[AsCommand(name: 'intakt:lanes:fill', description: 'Queue one FillBuildSlot message per configured build slot for every project with a weekly share above 0; queue workers then give each free slot to urgent work first, then to the next task of the project furthest behind its share')]
final readonly class FillBuildSlotsCommand
{
    /**
     * @param array<string, mixed>   $projects
     * @param array<int|string, int> $shares
     */
    public function __construct(
        private MessageBusInterface $commands,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slotCount,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
        #[Autowire(param: LanesServices::WEEKLY_SHARES)]
        private array $shares,
    ) {
    }

    // One fill per project with a share, because a release rolled back to reads each fill's project as the only one to ask.
    public function __invoke(SymfonyStyle $io, #[Argument('A configured project, only checked: the slots take urgent work first, then the tasks of the project furthest behind its weekly share')] string $project): int
    {
        if (!array_key_exists($project, $this->projects)) {
            $io->error(sprintf('No project named "%s" is configured.', $project));

            return Command::FAILURE;
        }

        $shared = ProjectsWithAShare::of($this->shares);
        foreach (range(1, $this->slotCount) as $slot) {
            foreach ($shared as $each) {
                $this->commands->dispatch(new FillBuildSlot($each, $slot));
            }
        }

        $io->success(sprintf('Queued %d fill(s) for %d build slot(s), one per slot for each of %d project(s) with a weekly share above 0; a queue worker gives each free slot to urgent work first, then to the next task of the project furthest behind its weekly share.', $this->slotCount * count($shared), $this->slotCount, count($shared)));

        return Command::SUCCESS;
    }
}
