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
     * @param array<string, list<string>> $entries by the floor's value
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

    // In the order of the floors and then of the paths given, because the same hits must read alike whatever the order of the owner's lists.
    /**
     * @param list<string> $paths
     *
     * @return list<FloorHit>
     */
    public function hitBy(array $paths): array
    {
        $hits = [];
        foreach (ApprovalFloor::cases() as $floor) {
            foreach (array_filter($paths, $this->lists[$floor->value]->lists(...)) as $path) {
                $hits[] = new FloorHit($floor, $path);
            }
        }

        return $hits;
    }
}
