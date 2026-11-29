<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;

// One row per pick, and one per hand-off, with the provider as subject, so the newest of a provider is one indexed read; any part of that row that does not fit makes the whole row read as none, so a half-read pick never names a wrong reset and a half-read hand-off never a wrong account.
#[AsAlias(AccountPicks::class)]
final readonly class LedgerAccountPicks implements AccountPicks
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        #[Target('stored')]
        private SerializerInterface $serializer,
        private LoggerInterface $logger,
    ) {
    }

    #[Override]
    public function record(AccountPick $pick): void
    {
        $payload = $this->serializer->serialize($this->payloadOf($pick), JsonEncoder::FORMAT);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::AccountPicked, $payload, $pick->provider->value));

        if (!$appended->succeeded()) {
            $this->logger->error('An account pick of provider {provider} was not recorded.', ['provider' => $pick->provider->value, 'pick' => $payload, 'reason' => $appended->failure]);
        }
    }

    #[Override]
    public function latestOf(Provider $provider): ?AccountPick
    {
        $recorded = $this->ledger->newestOfKindAbout(LedgerEventKind::AccountPicked, $provider->value);
        $payload = $recorded instanceof RecordedEvent ? $this->payloads->of($recorded, AccountPicked::class) : null;

        return $payload instanceof AccountPicked && $provider->value === $payload->provider ? $this->pickOf($payload, $provider) : null;
    }

    #[Override]
    public function recordHandOff(AccountHandOff $handOff): void
    {
        $left = $handOff->left;
        $payload = $this->serializer->serialize(new AccountHandedOff($left->provider->value, $left->name, $handOff->cause->value, $handOff->took->provider->value, $handOff->took->name, self::textOf($handOff->at)), JsonEncoder::FORMAT);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::AccountHandedOff, $payload, $left->provider->value));

        if (!$appended->succeeded()) {
            $this->logger->error('An account hand-off from {account} was not recorded.', ['account' => $left->key(), 'hand_off' => $payload, 'reason' => $appended->failure]);
        }
    }

    #[Override]
    public function latestHandOffOf(Provider $provider): ?AccountHandOff
    {
        $recorded = $this->ledger->newestOfKindAbout(LedgerEventKind::AccountHandedOff, $provider->value);
        $payload = $recorded instanceof RecordedEvent ? $this->payloads->of($recorded, AccountHandedOff::class) : null;

        return $payload instanceof AccountHandedOff && $provider->value === $payload->leftProvider ? $this->handOffOf($payload, $provider) : null;
    }

    private function payloadOf(AccountPick $pick): AccountPicked
    {
        $leftOut = array_map(static fn (LeftOutAccount $left): PickedLeftOut => new PickedLeftOut($left->account->provider->value, $left->account->name, $left->cause->value, $left->resetsAt instanceof DateTimeImmutable ? self::textOf($left->resetsAt) : null), $pick->leftOut);

        return new AccountPicked($pick->provider->value, $pick->picked?->name, $leftOut, self::textOf($pick->at));
    }

    // In UTC, because momentOf() reads back only the ATOM text this writes.
    private static function textOf(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM);
    }

    private function pickOf(AccountPicked $payload, Provider $provider): ?AccountPick
    {
        $at = $this->momentOf($payload->at);
        $picked = $this->accountOf($provider, $payload->picked);
        $read = array_map($this->leftOutOf(...), $payload->leftOut);
        $leftOut = array_values(array_filter($read, static fn (?LeftOutAccount $left): bool => $left instanceof LeftOutAccount));

        if (!$at instanceof DateTimeImmutable || (null !== $payload->picked && !$picked instanceof Account) || count($leftOut) !== count($read)) {
            return null;
        }

        return new AccountPick($provider, $picked, $leftOut, $at);
    }

    // Formatted again and compared, so an overflowing date (February 30) or another offset form (+0000) is refused instead of read as a moment the row never named; a NUL byte is refused first, because createFromFormat() throws a ValueError on one.
    private function momentOf(string $text): ?DateTimeImmutable
    {
        if (str_contains($text, "\0")) {
            return null;
        }

        $moment = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $text, new DateTimeZone('UTC'));

        return false !== $moment && $moment->format(DateTimeInterface::ATOM) === $text ? $moment->setTimezone(new DateTimeZone('UTC')) : null;
    }

    private function accountOf(Provider $provider, ?string $name): ?Account
    {
        return null !== $name && 1 === preg_match(Account::NAME_PATTERN, $name) ? new Account($provider, $name) : null;
    }

    private function leftOutOf(PickedLeftOut $left): ?LeftOutAccount
    {
        $provider = Provider::tryFrom($left->provider);
        $account = $provider instanceof Provider ? $this->accountOf($provider, $left->account) : null;
        $cause = LeftOutCause::tryFrom($left->cause);
        $resetsAt = null === $left->resetsAt ? null : $this->momentOf($left->resetsAt);

        if (!$account instanceof Account || !$cause instanceof LeftOutCause || (null !== $left->resetsAt && !$resetsAt instanceof DateTimeImmutable)) {
            return null;
        }

        return new LeftOutAccount($account, $cause, $resetsAt);
    }

    private function handOffOf(AccountHandedOff $payload, Provider $provider): ?AccountHandOff
    {
        $left = $this->accountOf($provider, $payload->left);
        $cause = HandOffCause::tryFrom($payload->cause);
        $tookProvider = Provider::tryFrom($payload->tookProvider);
        $took = $tookProvider instanceof Provider ? $this->accountOf($tookProvider, $payload->took) : null;
        $at = $this->momentOf($payload->at);

        if (!$left instanceof Account || !$cause instanceof HandOffCause || !$took instanceof Account || !$at instanceof DateTimeImmutable || $left->key() === $took->key()) {
            return null;
        }

        return new AccountHandOff($left, $cause, $took, $at);
    }
}
