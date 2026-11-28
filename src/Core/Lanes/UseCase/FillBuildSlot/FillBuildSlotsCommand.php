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
use Uri\Rfc3986\Uri;
use Uri\UriException;

#[AsCommand(name: 'intakt:lanes:fill', description: 'Queue a fill of every build slot for a project: each free slot takes the next task in the work source\'s order that no other slot holds, and a slot that still holds a task resumes it')]
final readonly class FillBuildSlotsCommand
{
    public function __construct(
        private MessageBusInterface $commands,
        private BuildSlots $buildSlots,
        #[Autowire(param: BuildServices::SLOTS)]
        private int $slots,
    ) {
    }

    // The tasks passed over after a build without a push are forgotten first, because an operator who fills the lane anew asks for them to be tried again.
    public function __invoke(SymfonyStyle $io, #[MapInput] FillBuildSlotsInput $input): int
    {
        $refusal = $this->refusalOf($input);

        if (null !== $refusal) {
            $io->error($refusal);

            return Command::FAILURE;
        }

        $forgotten = $this->buildSlots->forgetPassedOverIn($input->project);

        if ($forgotten > 0) {
            $io->writeln(sprintf('forgot %d passed-over task(s) of project %s, so the slots may build them again', $forgotten, $input->project));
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

        return $this->mayHoldCredentials($input->remote) ? 'The --remote option must not carry credentials (user info, a query or a fragment, or a URL that cannot be read): the fills are queued and the slots store the remote, so give the address alone and let git\'s credential helper supply the credentials when it fetches and pushes.' : null;
    }

    // Read as a URI, because a token hides in its user info, query or fragment. A remote without a host is refused by its marks alone, because an scp-like address such as "user:token@host:path" parses as a scheme and a path; one that cannot be read as a URI is refused as soon as it could be a URL, because nothing then says where its token would be, so only a plain local path passes unread.
    private function mayHoldCredentials(string $remote): bool
    {
        try {
            $uri = new Uri($remote);
        } catch (UriException) {
            return str_contains($remote, '://') || $this->holdsAMarkOfCredentials($remote);
        }

        if (null === $uri->getHost()) {
            return $this->holdsAMarkOfCredentials($remote);
        }

        return null !== $uri->getUserInfo() || null !== $uri->getQuery() || null !== $uri->getFragment();
    }

    private function holdsAMarkOfCredentials(string $remote): bool
    {
        return false !== strpbrk($remote, '@?#');
    }
}
