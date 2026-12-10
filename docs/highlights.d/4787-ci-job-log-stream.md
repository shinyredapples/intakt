## Symfony components

| HttpClient `stream()` for CI job logs | a failed GitHub Actions job's log is read chunk by chunk through `HttpClientInterface::stream()`, with `max_redirects` 0 on the API call so the installation token never follows the redirect to the storage host, a per-request `timeout` and `max_duration`, a cap on bytes and on line length, and `cancel()` once the excerpt has its lines; tested with `MockHttpClient` | in progress | T57 (#4428, part #4787), `src/Plugin/GitHubForge/Infrastructure/GitHubJobLogs.php` |
