## Symfony components

| HttpClient (owner decisions refused) | `GitHubCalls`, the one place in front of the scoped client `github.client` for every REST call with the installation's token, refuses a review that approves or requests changes and a review or comment that states the owner's `approve <sha>` or `changes <sha>`, before a request is sent; the tests record the requests with `MockHttpClient` | in progress | T64 (#6022, part 1 of #6017), `src/Plugin/GitHubForge/Infrastructure/OwnerOnlyWrites.php` |
