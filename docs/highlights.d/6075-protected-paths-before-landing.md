## Symfony components

| Messenger (a landing job delivered again) | the job that comes back once CI of the merged head is green checks the recorded merge against the protected paths the running Intakt was started with, so a path the owner protected between two deliveries still stops the push to main | in progress | T62 (#6075, part 1 of #6074), `src/Core/Merge/UseCase/Land/MergedHead.php` |
