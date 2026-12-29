# [Validator] `WordCount` counts punctuation marks as words

Fixed upstream on 2026-12-23 by `symfony/symfony#69995`, not in a release yet; nothing is filed. Versions: `symfony/validator` v8.2.2 (Intakt's pin and the newest release), `7.4.x-dev`, `8.1.x-dev`, `8.2.x-dev` and `8.3.x-dev`, PHP 8.5.12, ICU 76.1.

## What happens

Up to v8.2.2, `WordCountValidator` splits the value with `IntlBreakIterator::createWordInstance()` and counts every part that is not blank after `trim()`. ICU's word iterator also returns each punctuation mark as a part of its own, so a mark counts as a word: `. . .` passes `new WordCount(min: 3)`, and `tidy-up` counts as three words (`tidy`, `-`, `up`).

`reproduce.php` validates three values made of punctuation alone against `new WordCount(min: 3)` and prints:

```
". . ." => accepted as 3 words
"- - -" => accepted as 3 words
"! ? !" => accepted as 3 words
punctuation marks count as words
```

## Expected

Each value holds no word, so `min: 3` refuses it. ICU tells words from other parts through `getRuleStatus()` of the parts iterator: a part whose status is below `IntlBreakIterator::WORD_NONE_LIMIT` is no word. The upstream fix counts this way.

## Bug or intended

A bug, and upstream decided the same: `symfony/symfony#69995` is labeled `Bug` and was merged into `7.4`.

- The request (`symfony/symfony#6813`) asks for a `Length`-like constraint that counts words. The pull request that added it (`symfony/symfony#57716`) does not say what a word is.
- The documentation (`reference/constraints/WordCount`, read 2026-12-23) says the constraint checks "a given number of words", counted with `IntlBreakIterator` for the locale. It does not mention punctuation.
- `symfony/symfony#60270` (a bug fix on `7.2`) made `0` count as a word: it is about which parts are left out, not about marks.
- The one argument for "intended": the constraint's own test expected 4 words for `皆さん、こんにちは。` and 9 for `你好，世界！这是一个测试。`, counts that include the marks. `symfony/symfony#69995` changes them to 2 and 6.

`tidy-up` is two words after the fix (`tidy`, `up`): ICU breaks at the hyphen, and the hyphen no longer counts.

## Counts before and after the fix

`count` of the violation at locale `en`, on v8.2.2 and `8.3.x-dev` (70706bbe39), ICU 76.1. Valid input loses counts too: an emoji is no longer a word.

| Value | v8.2.2 | `8.3.x-dev` |
| --- | --- | --- |
| `. . .` | 3 | 0 |
| `Hello, world!` | 4 | 2 |
| `don't` | 1 | 1 |
| `tidy-up` | 3 | 2 |
| `3.14` | 1 | 1 |
| `0` | 1 | 1 |
| `My String 0` | 3 | 3 |
| `皆さん、こんにちは。` | 4 | 2 |
| `你好，世界！这是一个测试。` | 9 | 6 |
| `🎉` | 1 | 0 |
| `great 🎉 work` | 3 | 2 |

## Effect in Intakt

A finding's `title` in `src/Core/Review/Contract/Finding.php` must have 3 to 6 words. At the pinned v8.2.2, with `#[WordCount(min: 3, max: 6)]` a reviewer could pass `. . .` as a title, and a valid six-word title such as `The tidy-up step breaks cart discounts` was refused as too long, which makes the whole verdict unreadable. So the title does not use `WordCount`: a `#[Callback]` (`Finding::refuseOutsideThreeToSixWords()`) counts the parts between white space that hold a letter or digit and refuses fewer than three or more than six of them (`VerdictParserTest`). The rule stays after the fix: `8.3.x-dev` still counts that title as seven words.

## Upstream status

- **Checked:** 2026-12-23: `reproduce.php` (`php -d auto_prepend_file=vendor/autoload.php <path>/reproduce.php`), each version in a scratch project outside Intakt's `composer.json`, commits of `symfony/validator`.
- **Newest release, also Intakt's pin:** v8.2.2 (e0271cb307) still fails, exit code 1, with the output above. `php bin/console intakt:upstream:run`: `still fails  validator-word-count-counts-punctuation`.
- **Default branch:** `8.3.x-dev` (70706bbe39) refuses all three values and prints `REPRODUCTION PASSES`, exit code 0.
- **Maintained branches:** `7.4.x-dev` (ac8faf5ef6), `8.1.x-dev` (2ba44d3f6f) and `8.2.x-dev` (792c6a0233) pass the same way.
- **Releases with the fix:** none yet. No tag holds its commit; the next releases of `7.4`, `8.1` and `8.2` and 8.3.0 are expected to.
- **Owner's GitHub check (2026-12-07, not repeated here):** no issue or pull request in symfony/symfony covered it (searched `WordCount`, `WordCount punctuation`, `word count validator`, `WordCountValidator`, `IntlBreakIterator word`, issues and pull requests). No commit had touched `src/Symfony/Component/Validator/Constraints/WordCountValidator.php` since 2026-11-01; the last was `symfony/symfony#66310`, "[Validator] Reduce memory usage in WordCountValidator" (merged 2026-09-25). The default branch is `8.3`.
- **Pull requests and commits:** `symfony/symfony#69995`, "[Validator] Fix counting punctuation as words in `WordCountValidator`", another author's, opened and merged into `7.4` on 2026-12-23 (after the owner's check), commit 412143de in `symfony/validator`, merged up to `8.1`, `8.2` and `8.3`. Read through GitHub's REST API on 2026-12-23.
- **Form and branch:** nothing to file. A bug fix goes to the lowest maintained branch with the bug, which is `7.4` here (`WordCount` exists since 7.2; maintained: 7.4, 8.1, 8.2 and 8.3, `symfony.com/releases.json`, read 2026-12-23; the symfony/symfony pull request template names the same rule), and that is where the fix went.
- **Decision:** `not filed` (2026-12-23): `fixed upstream` by `symfony/symfony#69995`. A later `intakt:upstream:run` records the release it passes on.
