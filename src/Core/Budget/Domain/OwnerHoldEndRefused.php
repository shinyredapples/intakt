<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use InvalidArgumentException;

// The owner typed the end, so a refusal tells them how to write it instead of placing a hold that never or always holds.
final class OwnerHoldEndRefused extends InvalidArgumentException
{
}
