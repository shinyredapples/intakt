## Symfony components

| Clock and DomCrawler, one second boot of main after a timeout | a test moves the installed watcher's `ClockInterface` past main's 5-minute back-off with `ClockSensitiveTrait` and reads the banners of the installed board page with DomCrawler: one timeout with an empty log shows none and main boots again; a second one shows one | done | #6166 (part 1 of #6165), `tests/Core/Watcher/UseCase/WatchPullRequests/WatchTickWithFailedBootTest.php` |
