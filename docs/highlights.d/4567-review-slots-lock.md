## Symfony components

| Lock for the review slots, not waited for | a round start counts the install's free review slots again under one install-wide lock held until the start commits or rolls back; a start that finds the lock held, or every slot taken, starts nothing and leaves the head queued for the next tick | in progress | T57 (#4567, part of #4475), `src/Core/Watcher/Infrastructure/ReviewSlots.php` |
