## Symfony components

| Clock `MonotonicClock` for the deploy claim's wait, Process `InputStream` | `DeployOwnership::claim()` tries the deploy lock again every 50 ms for up to two seconds measured on the `MonotonicClock`, so a clock set back does not lengthen the wait; `DeployDrainTest` holds a lift or a deploy until it writes a line to the fixture's `InputStream`, so a deploy that waits through an undrain is tested in a forced order | in progress | T69 (#4741, part of #4716), `src/Core/Budget/Infrastructure/DeployOwnership.php`, `tests/Core/Budget/UseCase/Drain/DeployDrainTest.php` |
