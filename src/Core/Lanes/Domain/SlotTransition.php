<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

enum SlotTransition: string
{
    case Take = 'take';
    case Start = 'start';
    case Finish = 'finish';
    case Release = 'release';
}
