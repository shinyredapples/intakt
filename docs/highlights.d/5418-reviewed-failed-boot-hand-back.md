## Symfony components

| Console table of reviewed heads handed back after a failed boot | the same `intakt:lanes:handed-over` table now also lists a head that failed to boot after its review round started, once, with its full head and redacted reason, while the watcher withdraws that round's approval through the command bus's `MarkVerdictsStale` in the same settling; the line above the table says Intakt withdraws any approval of the head and retries a refused withdrawal | done | #5418 (part 1 of #5400), `src/Core/Watcher/UseCase/WatchPullRequests/SettleHead.php` |
