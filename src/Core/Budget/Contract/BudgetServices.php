<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

// The container ids and parameter names of this module, so config, code and tests never spell one twice.
final readonly class BudgetServices
{
    public const string CEILINGS = 'intakt.budget.ceilings';
    public const string PRICES = 'intakt.budget.prices';
    public const string PRICE_DATE = 'intakt.budget.price_date';
    // Taken by a reviewer's start around its admission check and its lease, and by a deploy while it closes review admission, so a reviewer admitted before the closure is running before the deploy looks for idle.
    public const string ADMISSION_LOCK = 'intakt.budget.review_admission';
    // Held by one deploy from its drain to its end, and by every process it started, so a second deploy is refused and an undrain keeps the drain while any of them runs.
    public const string DEPLOY_LOCK = 'intakt.budget.deploy';
    // The lock factory of DEPLOY_LOCK and its folder, on the data volume, because a deploy of a new image runs the new image beside the old one on the same database, and only a lock both images see keeps the new one from ending the old one's drain.
    public const string DEPLOY_LOCKS = 'intakt.budget.deploy_locks';
    public const string DEPLOY_LOCKS_DIRECTORY = 'intakt.budget.deploy_locks_directory';
}
