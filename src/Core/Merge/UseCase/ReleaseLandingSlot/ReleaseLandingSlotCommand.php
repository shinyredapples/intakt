<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\ReleaseLandingSlot;

use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'intakt:merge:release', description: 'Take a pull request\'s head out of its project\'s landing queue and, when it held the landing slot, give the slot to the next head: a marked blocker first, then the oldest ready one')]
final readonly class ReleaseLandingSlotCommand
{
    /**
     * @param array<string, mixed> $projects
     */
    public function __construct(
        private LandingQueue $landing,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] ReleaseLandingSlotInput $input): int
    {
        $why = LandingRelease::tryFrom($input->reason);
        if (null === $why) {
            $io->error(sprintf('"%s" is no reason to release; use one of %s.', $input->reason, implode(', ', array_column(LandingRelease::cases(), 'value'))));

            return Command::FAILURE;
        }

        if (!array_key_exists($input->project, $this->projects)) {
            $io->error(sprintf('No project named "%s" is configured.', $input->project));

            return Command::FAILURE;
        }

        try {
            $change = new ChangeId($input->change);
        } catch (ChangeIdEmpty $empty) {
            $io->error($empty->getMessage());

            return Command::FAILURE;
        }

        if (!$this->landing->release($input->project, $change, $why)) {
            $io->warning(sprintf('Pull request %s of project %s has no head waiting or landing.', $change->value, $input->project));

            return Command::SUCCESS;
        }

        $io->success(sprintf('Released pull request %s of project %s from landing (%s).', $change->value, $input->project, $why->value));

        return Command::SUCCESS;
    }
}
