<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

// Started by hand, because a slot is not freed yet once its task is built, so a recurring fill would only hold every slot.
#[AsCommand(name: 'intakt:lanes:fill', description: 'Queue one FillBuildSlot message per configured build slot; queue workers then ask every project with a weekly share above 0 and claim the next task of the one furthest behind its share')]
final readonly class FillBuildSlotsCommand
{
    /**
     * @param array<string, mixed> $projects
     */
    public function __construct(
        private MessageBusInterface $commands,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slotCount,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('A configured project, only checked: the slots take the tasks of the project furthest behind its weekly share')] string $project): int
    {
        if (!array_key_exists($project, $this->projects)) {
            $io->error(sprintf('No project named "%s" is configured.', $project));

            return Command::FAILURE;
        }

        foreach (range(1, $this->slotCount) as $slot) {
            $this->commands->dispatch(new FillBuildSlot($project, $slot));
        }

        $io->success(sprintf('Queued %d build slot(s) of project %s; a queue worker fills each with the next task of the project furthest behind its weekly share.', $this->slotCount, $project));

        return Command::SUCCESS;
    }
}
