<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

// What a project's limit on heads in flight says about its new tasks: lifted ones start only once the claim checks the room again under the admission lock.
enum NewTasks
{
    case Start;
    case Wait;
    case StartOnExpiringRoom;
}
