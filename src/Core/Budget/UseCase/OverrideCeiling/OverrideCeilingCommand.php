<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\OverrideCeiling;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\UseCase\Moment\AheadMoment;
use Intakt\Core\Budget\UseCase\Moment\MomentNotAccepted;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:budget:override', description: 'Set the ceiling of one account and window until a moment; it ends the budget back-off placed before it and keeps a failure back-off')]
final readonly class OverrideCeilingCommand
{
    public function __construct(
        private OwnerControls $controls,
        private AheadMoment $moments,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The account as provider or provider.name, such as claude or claude.team')] string $account,
        #[Argument('The window: five-hour or weekly')] string $window,
        #[Argument('The ceiling in percent, above 0 and at most 100')] float $percent,
        #[Argument('A UTC moment such as 2026-12-24T18:00 at which the configured ceiling returns')] string $until,
    ): int {
        $named = $this->accountOf($account);
        $of = UsageWindow::tryFrom($window);
        if (!$named instanceof Account || !$of instanceof UsageWindow) {
            $io->error('Name a known provider (and an account written like a, b_2) and a window: five-hour or weekly.');

            return Command::FAILURE;
        }

        try {
            $this->controls->overrideCeiling($named, $of, $percent, $this->moments->parse($until));
        } catch (CeilingOverrideRefused|MomentNotAccepted $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('The %s ceiling of %s is %s percent until %s.', $of->value, $named->key(), $percent, $until));

        return Command::SUCCESS;
    }

    private function accountOf(string $text): ?Account
    {
        [$provider, $name] = [...explode('.', $text, 2), Account::DEFAULT];
        $provider = Provider::tryFrom($provider);

        return $provider instanceof Provider && 1 === preg_match(Account::NAME_PATTERN, $name) ? new Account($provider, $name) : null;
    }
}
