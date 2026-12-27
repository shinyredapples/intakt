## Symfony components

| HttpClient (conditional branch delete) | a branch on GitHub is deleted through the scoped client `github.client` with one GraphQL `updateRefs` mutation that names the archived commit, sent once with the per-request `max_retries: 0`, so GitHub keeps a branch that moved; tested with `MockHttpClient` over a temporary bare remote and a push forced between the last read and the delete | in progress | T30 (#24), #6099 (part 2 of #6096), `src/Plugin/GitHubForge/Infrastructure/GitHubBranchCalls.php` |
