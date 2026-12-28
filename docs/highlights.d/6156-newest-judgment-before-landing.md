## Symfony components

| Messenger (a landing job and a newer review) | each delivery of the landing job reads the newest judgment of the head anew, and once more in the transaction that queues `FinishLanding` with the recorded push, so a head whose later review took its `merge` back never reaches main | in progress | #6156 (part 1 of #6114), `src/Core/Merge/UseCase/Land/MainPush.php`, `src/Core/Merge/UseCase/Land/NewerJudgment.php` |
