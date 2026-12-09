<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\OverrideCeiling;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\CeilingOverrideAccountTooLong;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:budget:override', description: 'Record a ceiling of one window of an account that holds until a UTC time')]
final readonly class OverrideCeilingCommand
{
    private const string EXPIRY_FORMAT = 'Y-m-d\TH:i:s\Z';
    private const float LOWEST_CEILING = 1.0;
    private const float HIGHEST_CEILING = 100.0;

    public function __construct(
        private DoctrineCeilingOverrides $overrides,
        private ClockInterface $clock,
    ) {
    }

    // Every owner control carries an expiry (docs/design/05-architecture/13-dashboard.md#controls), so the end is required.
    public function __invoke(SymfonyStyle $io, #[MapInput] OverrideCeilingInput $input): int
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        try {
            $override = new CeilingOverrideRecord($this->account($input->account), $this->window($input->window), $this->ceiling($input->ceiling), $this->expiry($input->until, $now), $now);
        } catch (OverrideNotUnderstood|CeilingOverrideAccountTooLong $refusal) {
            $io->error($refusal->getMessage());

            return Command::FAILURE;
        }

        $this->overrides->record($override);
        $io->success(sprintf(
            'Recorded a %s ceiling of %s%% for %s until %s UTC. Start decisions and the account ranking do not read it yet.',
            $override->usageWindow->value,
            $override->ceiling,
            $input->account,
            $override->until->format('Y-m-d H:i:s'),
        ));

        return Command::SUCCESS;
    }

    private function account(string $key): Account
    {
        [$provider, $name] = explode('.', $key, 2) + ['', ''];
        $knownProvider = Provider::tryFrom($provider);
        if (!$knownProvider instanceof Provider || 1 !== preg_match(Account::NAME_PATTERN, $name)) {
            throw OverrideNotUnderstood::because($key, 'an account is written as provider.name, such as claude_code.main');
        }

        return new Account($knownProvider, $name);
    }

    private function window(string $window): UsageWindow
    {
        return UsageWindow::tryFrom($window) ?? throw OverrideNotUnderstood::because($window, 'a window is one of '.implode(', ', array_column(UsageWindow::cases(), 'value')));
    }

    // Digits only, because is_numeric() would also take an exponent or a leading space.
    private function ceiling(string $ceiling): float
    {
        if (1 !== preg_match('/^\d{1,3}(?:\.\d+)?$/D', $ceiling) || (float) $ceiling < self::LOWEST_CEILING || (float) $ceiling > self::HIGHEST_CEILING) {
            throw OverrideNotUnderstood::because($ceiling, sprintf('a ceiling is a percent from %d to %d, such as 95 or 92.5', self::LOWEST_CEILING, self::HIGHEST_CEILING));
        }

        return (float) $ceiling;
    }

    // Formatted back and compared, because createFromFormat() silently rolls February 30 or hour 24 over into the next month or day; the four-digit year keeps the stored text sortable.
    private function expiry(string $until, DateTimeImmutable $now): DateTimeImmutable
    {
        $expiry = 1 === preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $until)
            ? DateTimeImmutable::createFromFormat('!'.self::EXPIRY_FORMAT, $until, new DateTimeZone('UTC'))
            : false;
        if (false === $expiry || $expiry->format(self::EXPIRY_FORMAT) !== $until) {
            throw OverrideNotUnderstood::because($until, 'give the expiry as a UTC time such as 2026-12-09T08:00:00Z');
        }

        if ($expiry <= $now) {
            throw OverrideNotUnderstood::because($until, 'the expiry is not ahead of now');
        }

        return $expiry;
    }
}
