<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use LogicException;

final class AdmittedHeadTakenOutsideRoundTransaction extends LogicException
{
    public static function create(): self
    {
        return new self('An admitted head is taken only inside the transaction of its round start.');
    }
}
