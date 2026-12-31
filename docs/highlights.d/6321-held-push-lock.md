## Symfony components

| Lock (held pushes) | one lock per task's issue, tried without waiting, covers the decision about a held CI push, its request to the owner and the ledger lines of its wait, so a run with an older commit never replaces the wait of a newer one | in progress | T64 (#6321), `src/Plugin/GitHubForge/UseCase/ApprovePush/PushGate.php` |
