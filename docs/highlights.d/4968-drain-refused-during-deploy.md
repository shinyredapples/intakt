## Symfony components

| Process `InputStream` and `waitUntil()` for the refused drain | `intakt:drain` writes its end only while it holds the deploy lock, so it is refused while a deploy runs; `DeployDrainTest` waits for a test deploy's claim with `waitUntil()`, runs `intakt:drain` in another process, then ends the deploy through its `InputStream` and drains again, so the refusal and the drain after the release are tested in a forced order | in progress | T69 (#4968, part of #4717), `src/Core/Budget/UseCase/Drain/DrainCommand.php`, `tests/Core/Budget/UseCase/Drain/DeployDrainTest.php` |
