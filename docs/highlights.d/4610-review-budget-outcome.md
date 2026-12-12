## Symfony components

| Serializer `#[Context]` with `SKIP_NULL_VALUES` on a new ledger key | The round budget's outcome (`merge` or `hand_over`) is a nullable `VerdictStepDone::$budget` written through the `stored` serializer only when set, so every `judge_done` row without an outcome, and every row an older release wrote, reads and writes byte for byte as before | in progress | #4601 (part #4610), `src/Core/Review/Contract/VerdictStepDone.php` |
