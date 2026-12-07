## Symfony components

| HttpClient 8 `MockResponse` status and headers for a rate-limited demo journey | the journeys' scripted HTTP client can answer a 429 with `Retry-After`, so `DemoRateLimitedJourneyTest` runs `intakt:demo` against a real consumer on SQLite and sees it end with the fixed busy message and exit 1 within seconds; details in `docs/architecture/journeys.md` | in progress | #4439 (part 3 of #2802), `src/Plugin/LocalGitForge/UseCase/ReviewChange/DemoReviewCommand.php`, `tests/Journeys/DemoRateLimitedJourneyTest.php` |
