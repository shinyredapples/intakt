<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Lanes\Domain\LaneProject;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'intakt:lanes:fill', description: 'Queue a fill of every build slot for a project: each free slot takes the next task in the work source\'s order that no other slot holds, and a slot that still holds a task resumes it')]
final readonly class FillBuildSlotsCommand
{
    public function __construct(
        private MessageBusInterface $commands,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slots,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] FillBuildSlotsInput $input): int
    {
        $refusal = $this->refusalOf($input);

        if (null !== $refusal) {
            $io->error($refusal);

            return Command::FAILURE;
        }

        foreach (range(1, $this->slots) as $slot) {
            $this->commands->dispatch(new FillBuildSlot($slot, new LaneProject($input->project, $input->remote, $input->image)));
            $io->writeln(sprintf('queued a fill of build slot %d', $slot));
        }

        return Command::SUCCESS;
    }

    private function refusalOf(FillBuildSlotsInput $input): ?string
    {
        if ($this->slots < 1) {
            return sprintf('The parameter %s is %d; it must be a whole number of at least 1.', BuildServices::SLOTS, $this->slots);
        }

        foreach (['remote' => $input->remote, 'image' => $input->image] as $name => $value) {
            if ('' === trim($value)) {
                return sprintf('The --%s option is required.', $name);
            }
        }

        return null;
    }
}
