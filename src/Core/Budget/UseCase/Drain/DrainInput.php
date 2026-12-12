<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The console builds this object per run for #[MapInput], so the container has no reason to hold it.
#[Exclude]
final class DrainInput
{
    #[Argument('When the drain ends by itself: a UTC time such as 2026-12-09T08:00, or a span from now such as "+2 hours". With --wait, give no end: every word after -- is the deploy command')]
    public ?string $until = null;

    // Not named "command", because the console application holds an argument of that name.
    /** @var list<string> */
    #[Argument('With --wait, the rest of the deploy command')]
    public array $words = [];

    #[Option('Run a deploy: drain for at most two hours, wait until no build or review round runs, run the command given after --, end its processes, then undrain')]
    public bool $wait = false;

    // The console fills the first argument before the list, so with --wait the command's first word lands in $until.
    /**
     * @return list<string>
     */
    public function deployCommand(): array
    {
        return null === $this->until ? $this->words : [$this->until, ...$this->words];
    }
}
