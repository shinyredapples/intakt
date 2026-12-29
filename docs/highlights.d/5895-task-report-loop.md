## Symfony components

| Console table of each task's week | `intakt:reviewer-for-loop:task-report` prints, from the ledger and what the forge says of the pull requests, a `SymfonyStyle` table with each task's builds, send-backs, hand-overs by cause, cycles to merge and tokens, then the totals; `--loop` (read with `#[MapInput]`) adds another loop's builds, send-backs and cycles, and a table with both sides | in progress | T72 (#354, parts #5893, #5894 and #5895), `src/Core/ReviewerForLoop/UseCase/TaskReport/TaskReportCommand.php` |
