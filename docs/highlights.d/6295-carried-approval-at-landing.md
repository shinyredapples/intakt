## Symfony components

| Messenger with Lock (a carried approval at landing) | each delivery of the landing job reads the owner's newest answers from the forge, records them and decides from them while it holds the change's publication lock, tried without waiting; a busy lock brings the job back in a minute as a `RecoverableMessageHandlingException`, so the head keeps its turn and an approval withdrawn on an earlier head never lands a later one | in progress | T64 (#6295), `src/Core/Merge/UseCase/Land/DependencyDecisionOpen.php` |
