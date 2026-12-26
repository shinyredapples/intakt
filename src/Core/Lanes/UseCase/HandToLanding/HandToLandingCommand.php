<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\HandToLanding;

use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The lane's door to the landing step until the review worker reads readiness itself (the later parts of #344), so a person can hand a head whose checks they confirmed.
#[AsCommand(name: 'intakt:lanes:land', description: 'Hand a head that is ready to land to its project\'s landing queue; a free landing slot goes to a marked blocker first, then to the oldest ready head')]
final readonly class HandToLandingCommand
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

    public function __invoke(SymfonyStyle $io, #[MapInput] HandToLandingInput $input): int
    {
        if (!array_key_exists($input->project, $this->projects)) {
            $io->error(sprintf('No project named "%s" is configured.', $input->project));

            return Command::FAILURE;
        }

        try {
            $change = new ChangeId($input->change);
            $head = new CommitId($input->head);
        } catch (ChangeIdEmpty|CommitIdMalformed $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        $this->landing->handReadyHead($input->project, $change, $head);
        $io->success(sprintf('Handed pull request %s at %s of project %s to landing; see intakt:merge:queue %s.', $change->value, $head->hash, $input->project, $input->project));

        return Command::SUCCESS;
    }
}
