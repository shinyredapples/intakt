# Journey page evidence (#5845)

The whole committed `docs/journey.md` after it was shortened to 159 lines, with its folded parts closed.

- `journey-<theme>-<width>.png`: light and dark, at 1280 (desktop) and 390 (phone) pixels wide, in headless Chromium.

The page was rendered locally with the npm packages `marked` and `github-markdown-css`, so the look is close to GitHub's but is not a capture of github.com or of the published site.

At both widths and in both themes every image loaded and nothing scrolled sideways, also with every folded part open.

No number was read from GitHub again: the weekly numbers of the three charts are those of the tables they replace, written by the same generator class (`ChartRegion`).
