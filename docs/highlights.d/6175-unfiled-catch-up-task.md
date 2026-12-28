## Symfony components

| Clock (a catch-up review's task the forge does not take) | `ClockInterface` spaces the tries: with every message for an hour after the rejection, then once an hour, each failed later try on record, and the first of them sends the owner one notice; a test moves a `MockClock` to each boundary | in progress | T66 (#6175, part of #6147), `src/Core/Review/UseCase/RunCatchUp/OwedTask.php`, `src/Core/Review/UseCase/RunCatchUp/UnfiledCatchUpTasks.php` |
