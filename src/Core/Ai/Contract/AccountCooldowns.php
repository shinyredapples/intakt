<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use DateTimeImmutable;
use SensitiveParameter;

interface AccountCooldowns
{
    // One minute because a provider that sends no reset still gets a pause, and it is the async transport's longest wait between two tries.
    public const int SECONDS_WITHOUT_RESET = 60;

    // At most a day, so a huge reset never puts an account or a pinned provider out of reach and the window stays inside its one-month period.
    public const int LONGEST_SECONDS = 86400;

    // For a failure that is no provider limit (an outage, a retryable error), which marks no limit and drops one a running window carried, because after a non-429 the account must never read as limited (issue #4437).
    public function coolDown(Account $account, ?int $resetInSeconds): void;

    // A provider's limit (a 429) is marked as one beside the window it saved, because only a positive mark may tell a limit apart from an outage (issue #4437).
    public function coolDownLimited(Account $account, ?int $resetInSeconds): void;

    // Apart from coolDownLimited(), because only a subscription plan's limit without a reset waits for the plan's own (issue #1749): the measured one, else the one a review job's CLI names in its message (issue #5983); marked as a limit like it. With the job's start, because a message that names a time without a day was written between it and now (issue #6086); without it, now stands in.
    public function coolDownUntilPlanResets(Account $account, #[SensitiveParameter] ?string $cliMessage = null, ?DateTimeImmutable $jobStartedAt = null): void;

    // A rejected key is remembered with its cooldown, because a wait for an account that rejected its key brings nothing back; it is reported to the owner once, because only the owner can fix it.
    public function coolDownRejected(Account $account): void;

    // Takes the moment the call was sent, because only an answer to a call sent after an account error was reported shows the error is gone.
    public function answered(Account $account, DateTimeImmutable $sentAt): void;

    public function isCoolingDown(Account $account): bool;

    public function isRejected(Account $account): bool;

    // True only while the account cools down with its limit mark, kept its key and its limit window was saved no later than $readAt, the instant before the wait was read, so a missing or refused mark, an ended window or a window saved after that read (which the read may not have seen) reads as an outage, never as a limit.
    public function isLimited(Account $account, DateTimeImmutable $readAt): bool;

    // False for a provider without accounts or with any account that is free or not limited, because an unsure read must fall back to the outage.
    public function isEveryAccountLimited(Provider $provider, DateTimeImmutable $readAt): bool;

    // False for a provider without accounts, because then nothing was rejected.
    public function isEveryAccountRejected(Provider $provider): bool;

    // Zero while the account is free, else at least a second, so a cooling account is never reported free and retried at once.
    public function secondsUntilFree(Account $account): int;

    // The instant its window frees a cooling account and null while it is free, because whole seconds added to a later clock read would move the end.
    public function freeAt(Account $account): ?DateTimeImmutable;

    // Zero while an account of the provider is free, so a reviewer moves to it at once.
    public function secondsUntilAnAccountIsFree(Provider $provider): int;
}
