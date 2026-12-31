## Symfony components

| Lock (held pushes) | one lock per task's issue, tried without waiting, covers a held CI push from resolving its head to the request to the owner and the ledger lines of its wait, so a run that comes late reads the branch's newest commit | in progress | T64 (#6321), `src/Plugin/GitHubForge/UseCase/ApprovePush/PushGate.php` |
