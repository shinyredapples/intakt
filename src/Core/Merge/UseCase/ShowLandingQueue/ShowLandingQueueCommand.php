<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\ShowLandingQueue;

use Intakt\Core\Merge\Contract\LandingBoards;
use Intakt\Core\Merge\Contract\LandingHead;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'intakt:merge:queue', description: 'Show which head holds a project\'s landing slot and which ready heads wait for it, marked blockers first, then oldest first')]
final readonly class ShowLandingQueueCommand
{
    /**
     * @param array<string, mixed> $projects
     */
    public function __construct(
        private LandingBoards $boards,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('The project, as named in the configuration')] string $project): int
    {
        if (!array_key_exists($project, $this->projects)) {
            $io->error(sprintf('No project named "%s" is configured.', $project));

            return Command::FAILURE;
        }

        $board = $this->boards->of($project);
        $io->writeln($board->holder instanceof LandingHead ? sprintf('Landing: %s, since %s UTC', $this->named($board->holder), $board->holder->holdsSlotSince?->format('Y-m-d H:i:s') ?? '-') : 'Landing: nothing');
        $io->writeln([] === $board->waiting ? 'Waiting to land: none' : 'Waiting to land: '.implode('; ', array_map($this->named(...), $board->waiting)));

        return Command::SUCCESS;
    }

    private function named(LandingHead $head): string
    {
        return sprintf('#%s at %s, ready %s UTC', $head->change->value, substr($head->head->hash, 0, 12), $head->readyAt->format('Y-m-d H:i:s'));
    }
}
