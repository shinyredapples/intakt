## Symfony components

| HttpClient | the lane reads a merged blocker's merge commit through `github.client` | in progress | #5168, `src/Core/Lanes/UseCase/LookAtQueuedHead/MergeMainAfterBlocker.php` |
| Lock per merge of main and per notice after a blocker | a run holds its lock until it ends, so a free one beside an accepted run means it was killed; a second look that finds the notice's lock taken posts nothing | in progress | #5168, `src/Core/Build/UseCase/ReworkPullRequest/InterruptedMergeOfMain.php`, `src/Core/Lanes/UseCase/LookAtQueuedHead/MergeMainAfterBlocker.php` |
