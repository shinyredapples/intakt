<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

final readonly class ProjectSummary
{
    public function __construct(
        public string $name,
        public int $rounds,
        public int $checkedRounds,
    ) {
    }

    /**
     * @param list<ReviewSummary> $reviews
     *
     * @return list<self>
     */
    public static function fromReviews(array $reviews): array
    {
        $rounds = [];
        $checked = [];

        foreach ($reviews as $review) {
            $rounds[$review->project] = ($rounds[$review->project] ?? 0) + 1;
            $checked[$review->project] = ($checked[$review->project] ?? 0) + (ReviewState::Checked === $review->state ? 1 : 0);
        }

        ksort($rounds, SORT_STRING);

        $projects = [];

        foreach ($rounds as $name => $count) {
            // A numeric project name became an integer key, and the name is a string again here because PHP turns such keys into integers.
            $projects[] = new self(strval($name), $count, $checked[$name]);
        }

        return $projects;
    }
}
