## Symfony components

| Lock for the review lane, not waited for | one turn of the review lane chooses its heads at a time; a turn that finds the lock held chooses nothing and leaves the heads due for the next turn; a chosen head leaves the queue only in its round start's transaction | in progress | T57 (#4586, part of #4566), `src/Core/Lanes/UseCase/AdmitToReviewLane/AdmitToReviewLane.php` |
