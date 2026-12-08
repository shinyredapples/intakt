<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use LogicException;

final class AdmittedHeadTakenOutsideRoundTransaction extends LogicException
{
    public static function of(ReviewLaneHead $head): self
    {
        return new self(sprintf('The admitted head %s of %s is taken only inside the open transaction of its round start, and Doctrine and the driver did not both confirm one.', $head->head, $head->project));
    }
}
