## Symfony components

| Messenger query for the earlier reviews of a head | when the text of a reviewed pull request changed, the watcher asks `query.bus` for the publication tokens of the earlier rounds of that head (`EarlierRoundsOnHead`), so a section one of them wrote is not taken for a person's edit | in progress | #6179, `src/Core/Review/Contract/EarlierRoundsOnHead.php`, `src/Core/Review/UseCase/ReadVerdicts/EarlierRoundsOnHeadHandler.php`, `src/Core/Watcher/UseCase/WatchPullRequests/StaleVerdicts.php` |
