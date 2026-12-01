<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One read of when each held account's last hold ends; an account with no entry was free. Ends and never whole-second waits, because a wait cannot say when it was counted from.
#[Exclude]
final readonly class AccountWaits
{
    /**
     * @param array<string, DateTimeImmutable> $ends
     */
    public function __construct(
        public array $ends,
    ) {
    }

    // Rounded up, because a hold that ends within the second still holds; a stored window, a ceiling and the call's own limit are compared by this one measure, and one that has ended counts as 0.
    public static function secondsLeft(DateTimeImmutable $end, DateTimeImmutable $now): int
    {
        return max(0, $end->getTimestamp() - $now->getTimestamp() + (int) ($end->format('u') > $now->format('u')));
    }

    // When a limit counted from now ends. At the longest cooldown by the whole second of $now, where an account window of that limit closes, so the limit is never later than the window saved for it.
    public static function limitEnd(DateTimeImmutable $now, int $seconds): DateTimeImmutable
    {
        return AccountCooldowns::LONGEST_SECONDS <= $seconds
            ? $now->setTimestamp($now->getTimestamp() + AccountCooldowns::LONGEST_SECONDS)
            : $now->modify(sprintf('+%d seconds', $seconds));
    }
}
