<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\OverrideCeiling;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverride;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\UseCase\Moment\AheadMoment;
use Intakt\Core\Budget\UseCase\Moment\MomentNotAccepted;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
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

    public function __invoke(SymfonyStyle $io, #[MapInput] OverrideCeilingInput $input): int
    {
        $account = $this->accountOf($input->account);
        $window = UsageWindow::tryFrom($input->window);
        if (!$account instanceof Account || !$window instanceof UsageWindow) {
            $io->error('Name a known provider (and an account written like a, b_2) and a window: five-hour or weekly.');

            return Command::FAILURE;
        }

        try {
            $this->controls->overrideCeiling(new CeilingOverride($account, $window, $input->percent, $this->moments->parse($input->until)));
        } catch (CeilingOverrideRefused|MomentNotAccepted $refused) {
            $io->error($refused->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf('The %s ceiling of %s is %s percent until %s.', $window->value, $account->key(), $input->percent, $input->until));

        return Command::SUCCESS;
    }

    private function accountOf(string $text): ?Account
    {
        [$provider, $name] = [...explode('.', $text, 2), Account::DEFAULT];
        $provider = Provider::tryFrom($provider);

        return $provider instanceof Provider && 1 === preg_match(Account::NAME_PATTERN, $name) ? new Account($provider, $name) : null;
    }
}
