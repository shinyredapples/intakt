## Symfony components

| Lock for catch-up reviews, not waited for | one catch-up review runs at a time on an install: the lock is held from the read of the queue until the result is stored, so a second worker starts none; nothing sends the message that starts one yet | in progress | T66 (#6073, part of #6034), `src/Core/Review/UseCase/RunCatchUp/RunCatchUpHandler.php` |
