<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

use Doctrine\ORM\Mapping as ORM;

// Mapped so the migrations and the schema tool describe one table; its rows are written and read with DBAL, because the mark commits in the transaction that queues the review.
#[ORM\Entity]
#[ORM\Table(name: 'maintainer_review_week')]
final readonly class QueuedReviewWeek
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public string $project,
        // The date of the week's Monday in UTC, as text, because only the day tells two weeks apart.
        #[ORM\Id]
        #[ORM\Column(length: 10)]
        public string $week,
    ) {
    }
}
