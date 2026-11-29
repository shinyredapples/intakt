<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Contract;

final class DashboardTopics
{
    // Listened to by every dashboard page, so an event for the whole shell (the project filter, the Waiting on you count) has one topic to be published on.
    public const string SHELL = 'dashboard/shell';

    // Apart from the shell topic, because only the History page resumes from a cursor, and every page that listened to stored events would replay them on its next load.
    public const string HISTORY = 'dashboard/history';
}
