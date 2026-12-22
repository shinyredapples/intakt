## Symfony components

| HttpClient | the lane reads a merged blocker's merge commit through `github.client` and hands the held red head to one merge of main | in progress | #5168, `src/Core/Lanes/UseCase/LookAtQueuedHead/MergeMainAfterBlocker.php` |
| Lock per merge of main and per notice after a blocker | the run holds its lock until it ends; the lane tries it without waiting, and a free lock beside an accepted run means the run was killed; a second look that finds the notice's lock taken posts nothing | in progress | #5168, `src/Core/Build/UseCase/ReworkPullRequest/InterruptedMergeOfMain.php`, `src/Core/Lanes/UseCase/LookAtQueuedHead/MergeMainAfterBlocker.php` |
