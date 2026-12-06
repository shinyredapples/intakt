## Symfony components
| Lock per hand-over, not waited for | one hand-over of a task's outcome at a time: the Needs-you record's check and append and the comment's read and post never interleave; a second hand-over of the same outcome is refused as busy and the next try completes it | in progress | T67 (#349, part #1572), `src/Core/Build/UseCase/HandOverTask/HandOverTask.php` |
