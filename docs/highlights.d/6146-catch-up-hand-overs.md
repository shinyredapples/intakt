## Symfony components

| Lock and Console (failed catch-up reviews) | `intakt:maintainer:catch-ups` lists the catch-up reviews whose retry failed too and asks for one more run; a `LockFactory` lock of its own, waited for, keeps two requests from both answering one failed run while a review holds the other lock | in progress | T66 (#6146, part of #6035), `src/Core/Maintainer/UseCase/RestartCatchUp/RestartCatchUpCommand.php`, `src/Core/Review/UseCase/RunCatchUp/CatchUpHandOvers.php` |
