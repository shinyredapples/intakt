<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Excluded because the console builds this object per run for #[MapInput], so the container has no reason to hold it.
#[Exclude]
final class DrainInput
{
    private const string SEPARATOR = '--';

    #[Argument('When the drain ends by itself: a UTC time such as 2026-12-09T08:00, or a span from now such as "+2 hours"; required without --wait')]
    public ?string $until = null;

    /**
     * @var list<string>
     */
    #[Argument('With --wait, after "--": the command to run on the idle install, with its arguments')]
    public array $deployCommand = [];

    #[Option('Deploy: drain, wait until no build runs, run the command after "--", then undrain')]
    public bool $wait = false;

    public function manualEnd(): string
    {
        // The end is required, because every owner control carries an expiry; undrain ends it early.
        if (null === $this->until) {
            throw DrainInputRefused::withoutAnEnd();
        }

        if ([] !== $this->deployCommand) {
            throw DrainInputRefused::withWordsAfterTheEnd();
        }

        return $this->until;
    }

    // Read from the typed words, because the console drops the separator, and without it an option meant for the command, or an end word given by mistake, would be read as Intakt's own or run as the command.
    /**
     * @return non-empty-list<string>
     */
    public function commandAfterTheSeparator(InputInterface $typed): array
    {
        $words = $typed instanceof ArgvInput ? $typed->getRawTokens() : [];
        $separator = array_search(self::SEPARATOR, $words, true);

        if (false === $separator) {
            throw DrainInputRefused::withoutTheSeparator();
        }

        $command = array_slice($words, $separator + 1);

        // An empty name can start nothing, and the deploy would learn that only after it had replaced an owner's drain and waited for idle.
        if ('' === ($command[0] ?? '')) {
            throw DrainInputRefused::withoutACommand();
        }

        if ([$this->until, ...$this->deployCommand] !== $command) {
            throw DrainInputRefused::withWordsBeforeTheSeparator();
        }

        return $command;
    }
}
