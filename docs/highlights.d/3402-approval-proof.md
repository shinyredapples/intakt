## Symfony components

| Serializer `#[Ignore]` on a proof | `Verdict`'s `ApprovalProof` is ignored by the serializer and the schema, so no model answer can claim a proof; only the vendor's check that counted the approval sets it, and `VerdictReceived` writes it to the ledger with `SKIP_NULL_VALUES` | in progress | T8, #3402: `src/Core/Review/Contract/Verdict.php` |
