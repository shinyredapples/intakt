<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Fixed texts, because they are recorded in place of a reason that can quote the model's answer, and so must hold none of it.
enum VerdictUnreadableStage: string
{
    case BrokenJson = 'the answer\'s verdict JSON did not parse';
    case NotOneText = 'the answer was not a single text';
    case WrongType = 'a verdict field had the wrong type or an unknown value';
    case UnknownField = 'the verdict had an unknown field';
    case MissingField = 'the verdict left out a required field';
    case NotMapped = 'the answer\'s JSON could not be mapped to a verdict';
    case FailedValidation = 'a field failed validation (path withheld)';
    case NotLedgerIds = 'the verdict named ids that are not ledger ids';
}
