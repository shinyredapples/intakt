<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowBoard;

use Symfony\Component\Validator\Constraints\PositiveOrZero;

// The page a board link asks for, as its Show more and Show the newest links write it; the project also chooses the top bar filter, like the other pages' project links.
final readonly class BoardPageQuery
{
    public function __construct(
        public ?string $project = null,
        public ?string $column = null,
        #[PositiveOrZero]
        public int $offset = 0,
    ) {
    }
}
