## Symfony components
| HttpClient `stream()` with `buffer` off and `max_duration` | reads a failed CI job's log in chunks, cuts it at 1 MiB and gives it up after 30 seconds, so a flooded log is never held whole before its excerpt is cut | in progress | T57 (#4428), `src/Plugin/GitHubForge/Infrastructure/GitHubFailedJobs.php` |
