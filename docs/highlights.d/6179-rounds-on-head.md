## Symfony components

| Messenger query for the reviews of a head | the watcher asks `query.bus` for the publication tokens of every round of a head (`RoundsOnHead`): when the text of a reviewed pull request changed, so a section an earlier round wrote is not taken for a person's edit, and before a fresh round reads the text, so the older writes are forgotten | in progress | #6179, `src/Core/Review/Contract/RoundsOnHead.php`, `src/Core/Review/UseCase/ReadVerdicts/RoundsOnHeadHandler.php`, `src/Core/Watcher/UseCase/WatchPullRequests/StaleVerdicts.php` |
