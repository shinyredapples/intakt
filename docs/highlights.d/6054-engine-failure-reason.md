## Symfony components

| Serializer `#[Context]` with `SKIP_NULL_VALUES` on a failure's reason | the reason of a container engine failure, without the login, is a nullable key of the `reviewer_failed` and unsettled `usage_recorded` rows, written only when there is one, so every other failure keeps the row it had and rows written before the key existed still read | done | #6054 (part 3 of #6051), `src/Core/Review/Contract/ReviewerFailed.php`, `src/Plugin/SymfonyAiVendor/Contract/UsageUnsettled.php` |
