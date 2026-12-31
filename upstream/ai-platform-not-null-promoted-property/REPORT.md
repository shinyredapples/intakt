# [Platform] `#[NotNull]` on a promoted nullable property leaves `null` in the schema type

Already reported as symfony/ai#3034, fixed in the open symfony/ai#3053; not filed (see `## Upstream status`). Versions: `symfony/ai-platform` v1.0.0-BETA1, PHP 8.5.12.

## What happens

`PropertyInfoDescriber` yields a promoted constructor property twice: once as the property (read) and once as the constructor parameter (write). `Describer::describeProperty()` runs every property describer on both subjects into the same schema. On the first pass `TypeInfoDescriber` writes `["string", "null"]` and `ValidatorConstraintsDescriber::describeNotNull()` removes `null`. On the second pass `TypeInfoDescriber` merges `["string", "null"]` back with `array_replace_recursive`, while `ValidatorConstraintsDescriber` returns early for a `ReflectionParameter`. The schema keeps `"nullable": false` beside a type that allows `null`.

`reproduce.php` builds the response format for a class with one `#[NotNull] ?string` promoted property and prints:

```
{"type":["string","null"],"nullable":false}
the type still allows null
```

## Expected

`{"type":"string","nullable":false}`: the constraint applies to the value whichever subject describes it.

## Effect in Intakt

`src/Core/Review/Contract/Finding.php` declares `title` and `kind` nullable, because findings stored before they existed have none, and puts `#[NotNull]` on both so a reviewer must give them. The schema sent to reviewers still has `null` in the type of both. For `title` that admits a `null` answer; for `kind` the `enum` lists only the five kinds, so a provider that holds the answer to the schema cannot give `null` there, though the type still names it. `StrictVerdictConverter` validates the answer and refuses a `null` title or kind, so the gap costs a refused answer, never a stored finding without them. No workaround: the `#[Schema]` attribute has no `type` option to pin the type.

## Upstream status

- **Pinned versions:** still fails (`php bin/console intakt:upstream:run`: `still fails  ai-platform-not-null-promoted-property`).
- **Development branch:** the subsplit `symfony/ai-platform` `main` cd9ec2cb (2026-11-20) has the same `Describer`, `TypeInfoDescriber` and the same entry and `describeNotNull()` in `ValidatorConstraintsDescriber`, so the bug stands; `Describer` there also adds `null` to the `enum` of a property whose type allows `null`, which would put `null` into the `kind` enum too.
- **Pull requests and issues:** duplicate check done. The open pull request [symfony/ai#3053](https://github.com/symfony/ai/pull/3053) (by another author, opened 2026-11-23, read on GitHub on 2026-11-29) fixes [symfony/ai#3034](https://github.com/symfony/ai/issues/3034), changes `Describer` and `ValidatorConstraintsDescriber` and names the promoted constructor property.
- **Decision:** `already reported` as [symfony/ai#3034](https://github.com/symfony/ai/issues/3034), with the fix in [symfony/ai#3053](https://github.com/symfony/ai/pull/3053). Nothing is filed. `symfony/ai#3053` was merged on 2026-12-20; `reproduce.php` passes on `symfony/ai` `main` at 91b57ec2 (2026-12-31). No release has it yet. Next step: the release that contains it.
