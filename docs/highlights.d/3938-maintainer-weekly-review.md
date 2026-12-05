## Symfony components

| Scheduler | the Maintainer's weekly flow review (`#[AsSchedule('maintainer')]`, one `RecurringMessage` per watched project every week from a fixed Monday 06:00 UTC), made `stateful()` with a cache pool and `processOnlyLastMissedRun(true)` so the consumer's hourly restart neither loses nor repeats a weekly run; consumed beside the watcher by the image's scheduler process, its message routed to `async` | in progress | #3938 (part 2 of #3936), `src/Core/Maintainer/UseCase/ReviewFlow/MaintainerSchedule.php` |

## Symfony AI Platform

| Structured output into typed objects (`asObject()`, Validator subscriber) | the Maintainer's weekly flow review session answers as a typed `FlowReviewAnswer` (`PlatformSubscriber::RESPONSE_FORMAT`, findings with cause, change and check), validated, with no toolbox and no message store | in progress | #3938 (part 2 of #3936), `src/Core/Maintainer/Infrastructure/FlowReviewAgent.php` |
