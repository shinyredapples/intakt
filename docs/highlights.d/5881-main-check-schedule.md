## Symfony components

| Scheduler (moved main) | a look every five minutes (`#[AsSchedule('main_check')]`, one `RecurringMessage`) queues a check of each project's main that moved past its gates cache; consumed beside the watcher by the image's scheduler process (`scheduler_main_check`), while a queue worker runs the check | in progress | #5881 (part of #5220), `src/Core/HandBack/UseCase/CheckMovedMains/MainCheckSchedule.php` |
| Lock (moved main) | one look at the projects' mains at a time across the install, tried without waiting, so no second check of main starts while one runs (`LockFactory`) | in progress | #5881 (part of #5220), `src/Core/HandBack/UseCase/CheckMovedMains/CheckMovedMainsHandler.php` |
