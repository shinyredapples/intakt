<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowBoard;

use Symfony\Component\Validator\Constraints\PositiveOrZero;

// One object, because each Show more link names the three together (#4861); an offset below zero answers 404, because no page of the board starts there.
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
