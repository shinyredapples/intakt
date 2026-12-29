## Symfony components

| Scheduler (stranded build claims) | a check (`#[AsSchedule('stranded_claims')]`, one `RecurringMessage` every five minutes) releases a build slot whose claim has no build running or queued; consumed beside the watcher by the image's scheduler process (`scheduler_stranded_claims`) | done | #5498 and #5852 (part 2 of #4502), `src/Core/Lanes/UseCase/ReleaseStrandedClaims/StrandedClaimsSchedule.php` |
