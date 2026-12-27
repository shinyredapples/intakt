## Symfony components

| Lock (owner send-back) | the rework reads the owner's standing send-back once, under the pull request's decision lock (tried without waiting), so an approval recorded after the task was picked refuses the rework, and the accepted run keeps the note it was accepted for | in progress | T64 (#6024, part 3 of #6017), `src/Core/Build/UseCase/ReworkPullRequest/DecideRework.php` |
