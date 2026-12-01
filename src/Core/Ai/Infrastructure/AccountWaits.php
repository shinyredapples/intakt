<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One read of every account's wait together with the time its last hold ends, because a hold ends that many seconds after its own lookup and the whole-second wait alone cannot say when that was.
#[Exclude]
final readonly class AccountWaits
{
    /**
     * @param array<string, int>               $waits
     * @param array<string, DateTimeImmutable> $ends
     */
    public function __construct(
        public array $waits,
        public array $ends,
    ) {
    }

    // Rounded up, because a hold that ends within the second still holds; a stored window, a ceiling and the call's own limit are compared by this one measure, and one that has ended counts as 0.
    public static function secondsLeft(DateTimeImmutable $end, DateTimeImmutable $now): int
    {
        return max(0, $end->getTimestamp() - $now->getTimestamp() + (int) ($end->format('u') > $now->format('u')));
    }

    // What each account's hold still has to run at $now, from its end and never from the whole-second wait of the read, because time passes between that read and a comparison made when the call ends.
    /**
     * @return array<string, int>
     */
    public function leftAt(DateTimeImmutable $now): array
    {
        $left = [];
        foreach ($this->ends as $name => $end) {
            $left[$name] = self::secondsLeft($end, $now);
        }

        return $left;
    }
}
