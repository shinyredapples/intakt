# Journey page evidence (#5517)

The committed `docs/journey.md` from its title to the timeline, without the tokens-by-account chart: three charts are left.

- `journey-<theme>-<width>.png`: light and dark, at 1280 (desktop) and 390 (phone) pixels wide, in headless Chromium.

The page was rendered locally with the npm packages `marked` and `github-markdown-css`, so the look is close to GitHub's but is not a capture of github.com or of the published site. The Mermaid timeline is replaced with `docs/journey/timeline.svg`, as `bin/pages` does.
