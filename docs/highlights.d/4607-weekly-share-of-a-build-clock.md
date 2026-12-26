## Symfony components

| Clock `ClockInterface` for a build's weekly share | one reading of the clock at the build's start and one at its end decide which weekly readings are trusted and whether the week's reset fell in between, so a test moves a `MockClock` across the trust limit, the reset and the start's own second | in progress | T40 (#4607, part of #4599), `src/Core/Budget/Infrastructure/MeasuredWeeklyUseMeter.php` |
