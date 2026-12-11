<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Core\Lanes\Contract\AdmittedReviewHead;
use LogicException;

final class AdmittedHeadMustComeFromTheLane extends LogicException
{
    public static function of(AdmittedReviewHead $admitted): self
    {
        return new self(sprintf('The head %s of %s was not admitted by the review lane, so it carries no queue entry to take.', $admitted->commit()->hash, $admitted->project()));
    }
}
