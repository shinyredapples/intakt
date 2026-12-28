## Symfony components

| Lock and Serializer (the task of a rejecting catch-up review) | under the install's one catch-up lock, the worker commits the review's result, files one unlabeled task and appends a `CatchUpTaskSettled` payload written by the named `stored` serializer; the next message reads the rows back and files what a stopped worker left, so either crash order ends in one task | in progress | T66 (#6147, part of #6035), `src/Core/Review/UseCase/RunCatchUp/CatchUpTasks.php`, `src/Core/Review/UseCase/RunCatchUp/DueCatchUps.php` |
