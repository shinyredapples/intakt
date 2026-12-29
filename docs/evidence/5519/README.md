# Journey page evidence (#5519)

The committed `docs/journey.md` from its title to the timeline, with its three weekly charts: merges per week, tokens per merged pull request, and issues closed and still open.

- `journey-<theme>-<width>.png`: light and dark, at 1280 (desktop) and 390 (phone) pixels wide, in headless Chromium.

The page was rendered locally with the npm packages `marked` and `github-markdown-css`, so the look is close to GitHub's but is not a capture of github.com or of the published site. The Mermaid timeline is replaced with `docs/journey/timeline.svg`, as `bin/pages` does.

No number was read from GitHub again:

- `merges-per-week` holds the seven weekly counts of the table it replaces. They went through the generator classes (`WeeklyMerges`, `ChartRegion`, `GroupedBarSvg`) and add up to the 1845 merges of the glance table.
- `tokens-per-merge` divides the tokens by the merge counts in the page's hidden line. The page was generated from the usage file that ends on 2026-12-12, so the chart was too: that version is `docs/journey/usage.jsonl` at commit `3adcdb769`. The newer file in the tree reaches the page with the next `bin/journey` run.
