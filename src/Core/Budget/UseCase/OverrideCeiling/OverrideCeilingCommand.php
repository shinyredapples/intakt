<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\OverrideCeiling;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Intakt\Core\Platform\Contract\ReportableFailure;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:budget:override', description: 'Set a ceiling for one account and window until a time, after which the configured ceiling applies again')]
final readonly class OverrideCeilingCommand
{
    private const array FORMATS = ['Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s', 'Y-m-d\TH:iP', 'Y-m-d\TH:i'];
    // The formats alone would move an offset of +00:99 into the hour, so the text must first have this exact shape.
    private const string MOMENT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)?$/D';
    // Beyond this year the moment has no four-digit UTC form, which the database stores and reads back.
    private const int LAST_YEAR = 9999;

    public function __construct(
        private CeilingOverrides $overrides,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] OverrideCeilingInput $input): int
    {
        try {
            $override = $this->overrideOf($input);
        } catch (ReportableFailure $failure) {
            $io->error($failure->getMessage());

            return Command::FAILURE;
        }

        $this->overrides->place($override);
        $io->success(sprintf(
            'The %s ceiling of %s is %s%% until %s.',
            $override->window->value,
            new Account($override->provider, $override->account)->key(),
            $override->ceiling,
            $override->until->format('Y-m-d\TH:i:s\Z'),
        ));

        return Command::SUCCESS;
    }

    /**
     * @throws CeilingOverrideRefused
     */
    private function overrideOf(OverrideCeilingInput $input): CeilingOverrideRecord
    {
        return new CeilingOverrideRecord(
            $this->accountOf($input->account),
            UsageWindow::tryFrom($input->window) ?? throw CeilingOverrideRefused::window($input->window),
            is_numeric($input->ceiling) && trim($input->ceiling) === $input->ceiling ? (float) $input->ceiling : throw CeilingOverrideRefused::ceiling($input->ceiling),
            $this->futureMomentOf($input->until),
        );
    }

    private function accountOf(string $key): Account
    {
        $parts = explode('.', $key, 2);
        $provider = Provider::tryFrom($parts[0]);
        if (2 !== count($parts) || !$provider instanceof Provider || 1 !== preg_match(Account::NAME_PATTERN, $parts[1])) {
            throw CeilingOverrideRefused::accountKey($key);
        }

        return new Account($provider, $parts[1]);
    }

    private function futureMomentOf(string $text): DateTimeImmutable
    {
        $moment = $this->momentOf($text)?->setTimezone(new DateTimeZone('UTC'));
        if (!$moment instanceof DateTimeImmutable || $moment <= $this->clock->now() || (int) $moment->format('Y') > self::LAST_YEAR) {
            throw CeilingOverrideRefused::expiry($text);
        }

        return $moment;
    }

    // A moment without an offset counts as UTC, and one the calendar would roll over (a 31st of June) is refused instead of moved.
    private function momentOf(string $text): ?DateTimeImmutable
    {
        if (1 !== preg_match(self::MOMENT, $text)) {
            return null;
        }

        foreach (self::FORMATS as $format) {
            $moment = DateTimeImmutable::createFromFormat('!'.$format, $text, new DateTimeZone('UTC'));
            $problems = DateTimeImmutable::getLastErrors();
            if ($moment instanceof DateTimeImmutable && (false === $problems || 0 === $problems['warning_count'])) {
                return $moment;
            }
        }

        return null;
    }
}
