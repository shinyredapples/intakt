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
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

#[AsCommand(name: 'intakt:budget:override', description: 'Record a ceiling of one window of an account that holds until a UTC time')]
final readonly class OverrideCeilingCommand
{
    private const string EXPIRY_FORMAT = 'Y-m-d\TH:i:s\Z';
    private const int LOWEST_CEILING = 1;
    private const int HIGHEST_CEILING = 100;

    public function __construct(
        private DoctrineCeilingOverrides $overrides,
        private CeilingStartGuard $guard,
        private ClockInterface $clock,
        private LockFactory $locks,
    ) {
    }

    // Every owner control carries an expiry (docs/design/05-architecture/13-dashboard.md#controls), so the end is required.
    public function __invoke(SymfonyStyle $io, #[MapInput] OverrideCeilingInput $input): int
    {
        try {
            [$override, $ended] = $this->placeUnderLock($input);
        } catch (OverrideNotUnderstood|CeilingOverrideAccountTooLong $refusal) {
            $io->error($refusal->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Recorded a %s ceiling of %s%% for %s until %s UTC. Start decisions and the account ranking use it until then, and from then on an older override still in force or else the configured ceiling.',
            $override->usageWindow->value,
            $override->ceiling,
            $input->account,
            $override->until->format('Y-m-d H:i:s'),
        ));
        if ($ended > 0) {
            $io->note('The override lifts the account from its ceiling, so a budget back-off in effect ended with it. A crash back-off keeps its own expiry.');
        }

        return Command::SUCCESS;
    }

    // One lock per account, because two overrides of its windows judge the relief against the overrides in force: read side by side, each would see the other window still blocked and neither would end the back-off the pair frees. The placement instant is read once the lock is held, so a wait cannot leave an expiry behind it.
    /**
     * @return array{CeilingOverrideRecord, int}
     */
    private function placeUnderLock(OverrideCeilingInput $input): array
    {
        $account = $this->account($input->account);
        $lock = $this->locks->createLock(sprintf('intakt-budget-override-%s.%s', $account->provider->value, $account->name));
        $lock->acquire(true);
        try {
            $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
            $override = new CeilingOverrideRecord($account, $this->window($input->window), $this->ceiling($input->ceiling), $this->expiry($input->until, $now), $now);

            return [$override, $this->recordRelievingBudgetBackOff($override)];
        } finally {
            $lock->release();
        }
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

    private function recordRelievingBudgetBackOff(CeilingOverrideRecord $override): int
    {
        $decidedOn = $this->overrides->budgetBackOffsInEffect($override->placedAt);
        if ($this->guard->relievedBy($override)) {
            return $this->overrides->recordEndingBudgetBackOff($override, $decidedOn);
        }

        $this->overrides->record($override);

        return 0;
    }
}
