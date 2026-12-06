## Symfony components

| Lock for the review lane, not waited for, with the `ClockInterface` deciding admission by age | the review lane takes queued heads under one lock tried without waiting, after every due head's CI was read without it, so a pending head holds no lock; a busy lock leaves the chosen heads due for the next turn | in progress | T57 (#4479, part 2 of #4454), `src/Core/Lanes/UseCase/AdmitToReviewLane/AdmitToReviewLane.php` |
