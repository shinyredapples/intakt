## Symfony components

| Scheduler | the resume task of interrupted steps (`#[AsSchedule('resume')]`, one `RecurringMessage` every 5 seconds, run by `messenger:consume scheduler_resume` in a consumer process of its own); it probes only while a step is interrupted or an outage is open | in progress | #4362, `src/Core/Watcher/UseCase/ResumeInterruptedSteps/ResumeInterruptedStepsSchedule.php`, `docker/entrypoint.sh` |
| Lock | one resume poll at a time (`LockFactory::createLock('resume-interrupted-steps')`, acquired without waiting; a busy lock skips the poll) | in progress | #4362, `src/Core/Watcher/UseCase/ResumeInterruptedSteps/ResumeInterruptedStepsHandler.php` |
