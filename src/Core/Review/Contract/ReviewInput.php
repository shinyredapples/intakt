<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Whether a review saw the whole change, so a dissent on a cut input never gets the proof that lets a split vote count it as approval.
enum ReviewInput: string
{
    case Whole = 'whole';
    case Cut = 'cut';
}
