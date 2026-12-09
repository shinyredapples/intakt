<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

// The container ids and parameter names of this module, so config, code and tests never spell one twice.
final readonly class BudgetServices
{
    public const string CEILINGS = 'intakt.budget.ceilings';
    public const string PRICES = 'intakt.budget.prices';
    public const string PRICE_DATE = 'intakt.budget.price_date';
    public const string DEPLOY_LOCK_DIRECTORY = 'intakt.budget.deploy_lock_directory';
    public const string DEPLOY_LOCKS = 'intakt.budget.deploy_locks';
}
