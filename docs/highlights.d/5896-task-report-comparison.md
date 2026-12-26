## Symfony components

| Console table of each task's week | `intakt:reviewer-for-loop:task-report` prints, from the ledger and what the forge says of the pull requests, a `SymfonyStyle` table with each task's builds, send-backs, hand-overs by cause, cycles to merge and tokens, then the totals; `--loop` (read with `#[MapInput]`) adds the same figures of another loop, as far as the ledger and the forge hold them, and a table with both sides | in progress | T72 (#354, parts #5893, #5894, #5895 and #5896), `src/Core/ReviewerForLoop/UseCase/TaskReport/TaskReportCommand.php` |
