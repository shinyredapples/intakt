<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Closure;

final readonly class ShareStanding
{
    /**
     * @param list<string> $order
     */
    private function __construct(
        private array $order,
    ) {
    }

    // Only projects with work and a share above 0 are ordered, so a project with nothing to build leaves its share to the others and a share of 0 keeps a project out.
    /**
     * @param array<int|string, int> $shares
     * @param list<string>           $withWork
     */
    public static function of(array $shares, WeeklyStarts $starts, array $withWork): self
    {
        $ordered = array_values(array_filter(
            array_unique($withWork),
            static fn (string $project): bool => ($shares[$project] ?? 0) > 0,
        ));
        usort($ordered, self::byStanding($shares, $starts));

        return new self($ordered);
    }

    /**
     * @return list<string>
     */
    public function order(): array
    {
        return $this->order;
    }

    // A name missing from the order counts as the front, so a project the order was read without is never held behind it; the share 0 check is separate.
    public function positionOf(string $project): int
    {
        $position = array_search($project, $this->order, true);

        return false === $position ? 0 : $position;
    }

    // Starts per share compared by cross multiplication, so no rounding decides; at equal standing the larger share goes first, then the name, so the order is stable.
    /**
     * @param array<int|string, int> $shares
     *
     * @return Closure(string, string): int
     */
    private static function byStanding(array $shares, WeeklyStarts $starts): Closure
    {
        return static function (string $first, string $second) use ($shares, $starts): int {
            $firstShare = $shares[$first] ?? 0;
            $secondShare = $shares[$second] ?? 0;

            $standing = ($starts->of($first) * $secondShare) <=> ($starts->of($second) * $firstShare);
            if (0 !== $standing) {
                return $standing;
            }

            $share = $secondShare <=> $firstShare;

            return 0 !== $share ? $share : strcmp($first, $second);
        };
    }
}
