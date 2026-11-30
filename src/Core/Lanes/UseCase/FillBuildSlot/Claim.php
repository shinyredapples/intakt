<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

enum Claim
{
    case Taken;
    // Another slot holds the task or its branch, or the task cannot start, so the slot passes it over.
    case Lost;
    // Another slot started a build while this one chose, so the project is no longer furthest behind its share and the slot chooses again.
    case Outranked;
}
