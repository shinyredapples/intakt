<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Domain;

use Intakt\Core\Git\Contract\ApprovalFloor;
use Intakt\Core\Git\Contract\FloorHit;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The owner's path lists of one project's hard floors. A path is on a floor only by being listed, never because of its name.
#[Exclude]
final readonly class ApprovalFloors
{
    /** @var array<string, ProtectedPaths> */
    private array $lists;

    /**
     * @param array<string, list<string>> $entries
     *
     * @throws ProtectedPathRefused
     */
    public function __construct(array $entries)
    {
        $lists = [];
        foreach (ApprovalFloor::cases() as $floor) {
            $lists[$floor->value] = new ProtectedPaths($entries[$floor->value] ?? []);
        }

        $this->lists = $lists;
    }

    // In the order of the paths given and each with its floors in one order, because the same hits must read alike whatever the order of the owner's lists.
    /**
     * @param list<string> $paths
     *
     * @return list<FloorHit>
     */
    public function hitBy(array $paths): array
    {
        $hits = [];
        foreach ($paths as $path) {
            $floors = array_values(array_filter(ApprovalFloor::cases(), fn (ApprovalFloor $floor): bool => $this->lists[$floor->value]->lists($path)));
            if ([] !== $floors) {
                $hits[] = new FloorHit($path, $floors);
            }
        }

        return $hits;
    }
}
