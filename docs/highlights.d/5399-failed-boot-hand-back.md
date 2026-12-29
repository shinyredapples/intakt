## Symfony components

| Console table of heads handed back after a failed boot | `intakt:lanes:handed-over` lists, below the handed-over heads, every head the watcher handed back because it failed to boot before any review round: a `SymfonyStyle` table with project, change, full head and the boot's redacted reason, under a line saying to push a fix; putting such a head back is refused, because the same commit would fail again | done | #5399 (part 1 of #5333), `src/Core/Lanes/UseCase/ReturnHandedOverHead/HandedOverHeadsCommand.php` |
