## Symfony components

| Clock `ClockInterface` for the pool's weekly pace | one reading of the clock per start decision fixes the instant at which every account of the pool is judged trusted and its own week's pace is taken, so a test moves a `MockClock`, or one that ticks on each read, across a reading's trust limit and a release second | done | T40 (#4634, part of #4603), `src/Core/Budget/Domain/CeilingStartGuard.php` |
