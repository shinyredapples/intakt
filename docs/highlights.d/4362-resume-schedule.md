## Symfony components

| Scheduler | the resume task of interrupted steps (`#[AsSchedule('resume')]`, one `RecurringMessage` every 5 seconds, run by `messenger:consume scheduler_resume` in the watcher's consumer process); it probes only while a step is interrupted | in progress | #4362, `src/Core/Watcher/UseCase/ResumeInterruptedSteps/ResumeInterruptedStepsSchedule.php`, `docker/entrypoint.sh` |
