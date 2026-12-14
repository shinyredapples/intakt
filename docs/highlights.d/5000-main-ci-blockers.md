## Symfony components

| HttpClient | The lane's automatic blocker marking (#5000, part of #4892): main's failed gates through the gate evidence read, the fix's changed paths through `GET .../compare/<base>...<head>` and the lock files' blobs through `GET .../contents/<path>?ref=<commit>` on `github.client`, then the blocker marks' two label writes, tested on the container with a scripted `MockHttpClient` | in progress | #5000, `src/Core/Lanes/UseCase/LookAtQueuedHead/MarkConfirmedBlocker.php`, `src/Plugin/GitHubForge/Infrastructure/GitHubComparedPaths.php` |
