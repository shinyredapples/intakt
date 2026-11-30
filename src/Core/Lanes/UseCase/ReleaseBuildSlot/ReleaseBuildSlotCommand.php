<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseBuildSlot;

use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'intakt:lanes:release', description: 'Park a task whose build cannot start for a reason of its own and queue its build slot to take the next task of the order')]
final readonly class ReleaseBuildSlotCommand
{
    /**
     * @param array<string, mixed> $projects
     */
    public function __construct(
        private MessageBusInterface $commands,
        private BuildSlots $slots,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] ReleaseBuildSlotInput $input): int
    {
        $reason = trim($input->reason);
        $refusal = $this->refusalOf($input, $reason);
        if (null !== $refusal) {
            $io->error($refusal);

            return Command::FAILURE;
        }

        $slot = $this->slots->holding($input->project, $input->task);
        if (null === $slot) {
            $io->error(sprintf('Task #%d of project %s holds no build slot.', $input->task, $input->project));

            return Command::FAILURE;
        }

        $this->commands->dispatch(new ReleaseBuildSlot($input->project, $slot, $input->task, $reason));
        $io->success([
            sprintf('Queued the release of build slot %d; a queue worker parks task #%d and fills the slot with the next task of its order.', $slot, $input->task),
            sprintf('Task #%d waits: %s', $input->task, $reason),
        ]);

        return Command::SUCCESS;
    }

    private function refusalOf(ReleaseBuildSlotInput $input, string $reason): ?string
    {
        if (!array_key_exists($input->project, $this->projects)) {
            return sprintf('No project named "%s" is configured.', $input->project);
        }

        if ('' === $reason) {
            return sprintf('Say why task #%d cannot start; the reason is kept on the task while it waits.', $input->task);
        }

        return null;
    }
}
