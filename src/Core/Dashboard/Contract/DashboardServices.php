<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Contract;

// The parameter and service names of this module, so config and code never spell one twice.
final readonly class DashboardServices
{
    public const string BOARD_HEADLINES = 'intakt.dashboard.board_headlines';
    public const string FORGE_VERDICTS = 'intakt.dashboard.forge_verdicts';
    public const string HEALTH_PUSHES = 'intakt.dashboard.health_pushes';
    public const string HEALTH_SINCE = 'intakt.dashboard.health_since';
    public const string SAMPLE_REPOSITORY = 'intakt.dashboard.sample_repository';
    public const string STATUS_PAGES = 'intakt.dashboard.status_pages';
    public const string PROJECT_FILE_KEYS = 'intakt.dashboard.project_file_keys';
    public const string PROJECT_FILE_VARIABLE = 'intakt.dashboard.project_file_variable';
    public const string WAITING_PAGES = 'intakt.dashboard.waiting_pages';
}
