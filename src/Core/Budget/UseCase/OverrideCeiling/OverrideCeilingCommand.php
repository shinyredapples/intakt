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
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Infrastructure\AccountReadingLock;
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
    private const int LOWEST_CEILING = 1;
    private const int HIGHEST_CEILING = 100;
    // Longer than any write should stall, because the store checks the expiry only once before its commit, so a shorter override could expire and still end the back-off.
    private const int BACK_OFF_END_MARGIN_SECONDS = 300;

    public function __construct(
        private DoctrineCeilingOverrides $overrides,
        private ClockInterface $clock,
        private CeilingStartGuard $guard,
        private AccountReadingLock $lock,
    ) {
    }

    // Every owner control carries an expiry (docs/design/05-architecture/13-dashboard.md#controls), so the end is required.
    public function __invoke(SymfonyStyle $io, #[MapInput] OverrideCeilingInput $input): int
    {
        try {
            $account = $this->account($input->account);
            [$override, $ended] = $this->lock->around($account, fn (): array => $this->place($account, $input));
        } catch (OverrideNotUnderstood|CeilingOverrideAccountTooLong $refusal) {
            $io->error($refusal->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Recorded a %s ceiling of %s%% for %s until %s UTC. Start decisions and the account ranking use it until then, and from then on an older override still in force or else the configured ceiling. %s An override ends a budget back-off in effect only when it lifts the ceiling holding the account and runs for at least %d minutes. A crash back-off can still hold the account until it ends.',
            $override->usageWindow->value,
            $override->ceiling,
            $input->account,
            $override->until->format('Y-m-d H:i:s'),
            $ended ? 'It ended the budget back-off.' : 'It ended no budget back-off.',
            intdiv(self::BACK_OFF_END_MARGIN_SECONDS, 60),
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

    // The placement is read under the account's lock, so an override committed by a competing command is always placed before it and is part of what the decision sees.
    /**
     * @return array{CeilingOverrideRecord, bool}
     */
    private function place(Account $account, OverrideCeilingInput $input): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $override = new CeilingOverrideRecord($account, $this->window($input->window), $this->ceiling($input->ceiling), $this->expiry($input->until, $now), $now);

        return [$override, $this->record($override)];
    }

    private function window(string $window): UsageWindow
    {
        return UsageWindow::tryFrom($window) ?? throw OverrideNotUnderstood::because($window, 'a window is one of '.implode(', ', array_column(UsageWindow::cases(), 'value')));
    }

    // Digits only, because is_numeric() would also take an exponent or a leading space; at most two decimals, so a float cast can never round a value such as 0.99999999999999999999 onto a bound, and the bounds are checked on the digits.
    private function ceiling(string $ceiling): float
    {
        $digits = [];
        if (1 !== preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/D', $ceiling, $digits)) {
            throw $this->ceilingNotUnderstood($ceiling);
        }

        $whole = (int) $digits[1];
        $fraction = rtrim($digits[2] ?? '', '0');
        if ($whole < self::LOWEST_CEILING || $whole > self::HIGHEST_CEILING || (self::HIGHEST_CEILING === $whole && '' !== $fraction)) {
            throw $this->ceilingNotUnderstood($ceiling);
        }

        return (float) $ceiling;
    }

    private function ceilingNotUnderstood(string $ceiling): OverrideNotUnderstood
    {
        return OverrideNotUnderstood::because($ceiling, sprintf('a ceiling is a percent from %d to %d with at most two decimals, such as 95, 92.5 or 92.25', self::LOWEST_CEILING, self::HIGHEST_CEILING));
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

    // The positions are read before the decision and the lock is held until the write commits, so a reading recorded meanwhile cannot change what the decision saw, and a back-off placed after the read keeps its end.
    private function record(CeilingOverrideRecord $override): bool
    {
        $positions = $this->overrides->budgetBackOffPositions($override->placedAt);
        if (!$this->outlastsTheMargin($override) || !$this->guard->relievedBy($override)) {
            $this->overrides->record($override);

            return false;
        }

        return $this->overrides->recordEndingBudgetBackOff($override, $positions);
    }

    private function outlastsTheMargin(CeilingOverrideRecord $override): bool
    {
        return $override->placedAt->modify(sprintf('+%d seconds', self::BACK_OFF_END_MARGIN_SECONDS)) <= $override->until;
    }
}
