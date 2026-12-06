## Symfony components

| Messenger | requeues a reviewer message the start gate refuses with a fixed 60-second `DelayStamp` only when the reviewer is not `Interrupted`; an interrupted reviewer gets no delay and waits for the next passing check of the resume poll, which queues it again | in progress | #4362, `src/Core/Review/UseCase/RunReviewRound/ReviewWithReviewerHandler.php`, `src/Core/Watcher/UseCase/ResumeInterruptedSteps/`, `tests/Core/Watcher/UseCase/ResumeInterruptedSteps/InterruptedStepContractTest.php` |
