## Symfony components

| Lock (owner approval) | the watcher records an owner's approval of a published round under the change's publication lock (`PublicationHolds`), tried without waiting, and reads the ledger again while it holds it, so two overlapping passes write one `owner_approved_head` line and a publication that replaced the round meanwhile gets none; a busy lock leaves the approval to the next pass | in progress | #5040 (part of #4920), `src/Core/Watcher/UseCase/WatchPullRequests/OwnerApprovedHeads.php` |
