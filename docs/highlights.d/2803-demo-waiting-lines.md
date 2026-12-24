## Symfony components

| Console output of a running wait | `intakt:demo` prints which Code reviewers it waits on through `OutputInterface::writeln()`, one line per change of the round, with role names escaped by `OutputFormatter::escape()`; `DemoWaitingJourneyTest` reads the line from the running process with Process's `waitUntil()` before it releases the verdict | in progress | #2803 (part 3 of #2790), `src/Plugin/LocalGitForge/UseCase/ReviewChange/PrintedProgress.php`, `tests/Journeys/DemoWaitingJourneyTest.php` |
