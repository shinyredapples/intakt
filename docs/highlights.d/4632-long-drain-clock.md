## Symfony components

| Clock `ClockInterface` for the long drain notice | one reading of the clock per read of the owner notices decides whether the drains in effect started more than two hours ago, so a test moves a `MockClock` across the threshold instead of waiting | in progress | T69 (#4632, part of #351), `src/Core/Budget/Infrastructure/DoctrineOwnerNotices.php` |
