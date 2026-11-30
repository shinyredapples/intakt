<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Contract;

final class DashboardTopics
{
    // Listened to by every dashboard page, so an event for the whole shell (the project filter, the Waiting on you count) has one topic to be published on.
    public const string SHELL = 'dashboard/shell';

    // Listened to only by the Waiting on you page, because its list and panels are pushed whole and no other page holds their targets.
    public const string WAITING = 'dashboard/waiting';

    // Apart from the shell topic, because only the History page resumes from a cursor, and every page that listened to stored events would replay them on its next load.
    public const string HISTORY = 'dashboard/history';

    // One topic per project page, because a page listening to every project's update would be sent streams that name elements it does not show.
    public const string PROJECT_PATTERN = 'dashboard/projects/:project';

    public static function projectPage(string $elementId): string
    {
        return str_replace(':project', $elementId, self::PROJECT_PATTERN);
    }
}
