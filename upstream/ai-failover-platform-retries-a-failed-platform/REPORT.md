# [Failover Platform] A failed platform is called again on the next call, whatever its rate limiter says

Fix pull request `symfony/ai#2890` merged on 2026-12-27, not in a release yet (checked 2026-12-28); the same day `symfony/ai#3282` removed the class. Versions: `symfony/ai-failover-platform` v1.0.0-BETA1, `symfony/ai-platform` v1.0.0-BETA1, `symfony/rate-limiter` v8.1.10, PHP 8.5.12.

## What happens

`FailoverPlatform::do()` records a failed platform in `$failedPlatforms` and consumes a token of its limiter, but on the next call it invokes every platform in order again: the limiter's answer only decides whether the platform is removed from `$failedPlatforms`, never whether it is skipped, and `$failedPlatforms` is never read otherwise. A platform that is down is therefore called first on every call.

The limiter is also created with `$platform::class` as its key, and the OpenAi, Ollama and Anthropic factories all return `Symfony\AI\Platform\Platform`, so every platform shares one limiter (the documented Ollama-to-OpenAI example included), not only two accounts of one provider: a failure of one uses up the tokens of all. Successful calls consume a token too.

`reproduce.php` shows the two apart. First it gives the platform a failing and a working platform of two different classes (so each has a limiter of its own) and a limiter of one token per hour, and calls it twice. Then it records the limiter keys of one call over two failing platforms of one class and a working one. It prints:

```
retry: the failing platform was called 2 times, the working one 2 times
a failed platform is called again on the next call
limiter keys of two failing platforms and a working one: FailingPlatform, FailingPlatform, WorkingPlatform
two platforms of one class share one limiter
```

## Expected

A platform that is in `$failedPlatforms` is skipped until its limiter allows a retry, so the failing platform is called once; and each platform has a limiter of its own (for example keyed by its position or a name), not one per class.

## Effect in Intakt

`src/Core/Ai/Infrastructure/AccountFailoverPlatform.php` picks the accounts that are not cooling down itself and, since #6202, tries them in a loop of its own, so the bug does not reach Intakt. The package is a dev dependency for this reproduction. Before that, it built a `FailoverPlatform` over only those accounts for each call, with a limiter that never limits.

## Upstream status

- **Checked:** 2026-11-14. Ran against the default branch `main` of `symfony/ai` (c4cb5da): still fails, the failing platform is called 2 times and the limiter keys are `FailingPlatform, FailingPlatform, WorkingPlatform`. The newest release, v1.0.0-BETA1, fails the same way: `php bin/console intakt:upstream:run` prints `still fails  ai-failover-platform-retries-a-failed-platform`. At the head of #2890 (cf789ecd0822) the reproduction passes.
- **Existing issue or pull request:** #1953 (the stalled `FailoverProvider` plan) does not mention the limiter; no issue was filed, the fix pull request below replaces it.
- **Pull requests and commits:** the open #2890 (`[Platform][Failover] Skip a failed platform and limit each platform on its own`, created 2026-11-06, updated 2026-11-14, head cf789ecd0822) fixes both cases (checked 2026-11-15 at `symfony/ai` `main` 1220483ebd24). With `src/platform` of its head swapped into a scratch copy of `vendor/`, `reproduce.php` prints `the failing platform was called 1 times`, limiter keys `0, 1, 2` and `REPRODUCTION PASSES`; at `main` it still fails. #1808 and #1864 are still open, #1452 (load balanced platform) is open too. Searched with `is:pr FailoverPlatform` and `is:pr failover rate limiter`. Commits: `git log v1.0.0-BETA1..origin/main -- src/platform/src/Bridge/Failover/` lists none.
- **Follow-up commit (2026-11-14):** cf789ecd answers the review of #2890: a platform skipped because its limiter has no room gets a last try when no other platform answers, instead of no try at all.
- **Status:** `fix pull request merged` (`symfony/ai#2890`, 2026-12-27). Once a release carries it: record that release here (`src/Core/Ai/Infrastructure/AccountFailoverPlatform.php` no longer uses the class, #6202). Checked 2026-11-22: `symfony/ai#2890` was open at head cf789ecd0822, approved by a reviewer on 2026-11-21, with the `Status: Reviewed` label.
- **State on 2026-12-07:** `symfony/ai#2890` open at head cf789ecd, labels `Bug`, `Platform` and `Status: Reviewed`. wachterjohannes approved it on 2026-11-21 and left the choice between the strict skip and the last try of skipped platforms to chr-hertel; no answer since (GitHub REST API, #5874).
- **State on 2026-12-28:** `symfony/ai#2890` merged on 2026-12-27 as `d01f1e372744`. The same day `symfony/ai#3282` (`6a2a7bf39ada`) removed `FailoverPlatform` and its factory and added `FailoverModelRouter` and `FailoverProvider` (read on GitHub, #6200). The newest release is still v1.0.0-BETA1.
- **Run on the new classes (2026-12-28, `symfony/ai` `main` b4adbb89e6b4):** with a limiter of one token per hour, a provider that throws `RateLimitExceededException` is asked once in two calls. One that throws a plain `RuntimeException` is asked twice, because only retryable, authentication, transport and server errors count against the limiter. Each provider has a limiter key of its own (its name and a number, read from the code). `reproduce.php` tests the removed class, so it cannot run on a release with this change.
