<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Contract;

// Other modules link to a dashboard page by these names, so they never spell the route twice.
final readonly class DashboardRoutes
{
    public const string PREFIX = 'dashboard_';
    public const string SHOW_BOARD = self::PREFIX.'show_board';
    // The query flag that opens the board itself on a phone, which otherwise lands on Waiting on you.
    public const string BOARD_FLAG = 'board';
    // The column (its slug) whose Show more was followed, and how many of its pages the board then shows, because the board reads only the cards it shows.
    public const string BOARD_COLUMN = 'column';
    public const string BOARD_PAGES = 'pages';
    public const string RUN_SETUP = self::PREFIX.'run_setup';
    public const string LIST_PROJECTS = self::PREFIX.'list_projects';
    public const string SHOW_PROJECT = self::PREFIX.'show_project';
    public const string SHOW_PROJECT_OVERVIEW = self::PREFIX.'show_project_overview';
    public const string ADD_PROJECT = self::PREFIX.'add_project';
    public const string LIST_REVIEWS = self::PREFIX.'list_reviews';
    public const string LIST_WAITING = self::PREFIX.'list_waiting';
    public const string SHOW_TRENDS = self::PREFIX.'show_trends';
    public const string SHOW_HISTORY = self::PREFIX.'show_history';
    public const string SEARCH = self::PREFIX.'search';
    public const string SHOW_COMPONENTS = self::PREFIX.'show_components';
    public const string SHOW_REVIEW = self::PREFIX.'show_review';
    public const string SHOW_REVIEW_RECORD = self::PREFIX.'show_review_record';
    public const string SHOW_FINDING = self::PREFIX.'show_finding';
    public const string START_REVIEW = self::PREFIX.'start_review';
    public const string START_FIRST_REVIEW = self::PREFIX.'start_first_review';
    public const string KEEP_PROVIDER_KEY = self::PREFIX.'keep_provider_key';
    public const string STOP_REVIEW = self::PREFIX.'stop_review';
    public const string STOP_ROUND = self::PREFIX.'stop_round';
    public const string SHOW_TASK = self::PREFIX.'show_task';
    public const string SHOW_DEMO = self::PREFIX.'show_demo';
    public const string PLAY_DEMO = self::PREFIX.'play_demo';
    public const string SHOW_STATUS = self::PREFIX.'show_status';
    public const string SHOW_HEALTH = self::PREFIX.'show_health';
    public const string SHOW_LANES = self::PREFIX.'show_lanes';
    public const string SHOW_TEAM = self::PREFIX.'show_team';
    public const string SHOW_SETTINGS = self::PREFIX.'show_settings';
}
