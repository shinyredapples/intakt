<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Why a head was refused after its round started, because the owner must tell a cancelled CI run from a failed check in the withdrawal's status.
enum WithdrawalCause: string
{
    case FailedCheck = 'failed_check';
    case CiCancelled = 'ci_cancelled';
    // A cause of its own, because the head is unchanged and an approval counts only for the pull request text it was given on.
    case TextRewritten = 'text_rewritten';
}
