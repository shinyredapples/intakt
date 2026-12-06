## Symfony components

| Console `#[MapInput]` for the rework run's options | `intakt:build:rework` reads its project, pull request number and the `--remote`, `--directory` and `--image` of the rework run into one `ReworkPullRequestInput` object, and refuses a missing option before any decision is recorded | in progress | #4396 (part 3 of #1817), `src/Core/Build/UseCase/ReworkPullRequest/ReworkPullRequestInput.php` |
