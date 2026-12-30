<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Merge\Contract\LandingBoard;
use Intakt\Core\Merge\Contract\LandingBoards;

final class ShownLandingBoard implements LandingBoards
{
    public function __construct(public ?LandingBoard $board = null)
    {
    }

    public function of(string $project): LandingBoard
    {
        return $this->board ?? LandingBoard::empty();
    }
}
