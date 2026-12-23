# Journey page evidence (#5518)

The committed `docs/journey.md` from its title to the timeline, with one issue chart instead of two: two charts are left.

- `journey-<theme>-<width>.png`: light and dark, at 1280 (desktop) and 390 (phone) pixels wide, in headless Chromium.

The page was rendered locally with the npm packages `marked` and `github-markdown-css`, so the look is close to GitHub's but is not a capture of github.com or of the published site. The Mermaid timeline is replaced with `docs/journey/timeline.svg`, as `bin/pages` does.

The numbers of `issues-closed-and-open` were not read from GitHub again. The daily counts the page showed before went through the same generator class (`IssueChart`), and each week's open count equals that day's row in the former table of open issues.
