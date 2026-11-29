<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// The value is the dot's class on the Health page, so a state needs no logic in the template.
enum PieceState: string
{
    case Working = 'ok';
    case Broken = 'broken';
    case Idle = 'idle';
}
