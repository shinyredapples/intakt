## Symfony components
| Lock per task's hand-over, not waited for | one hand-over of a task at a time: the read of its key, the Needs-you record's check and append and the comment's read and post never interleave; a second hand-over of the same task is refused as busy and the next try completes it | in progress | T67 (#349, part #1572), `src/Core/Build/UseCase/HandOverTask/HandOverTask.php` |
