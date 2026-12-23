# The journey page

## In short

- `docs/journey.md` tells the story by hand and holds generated regions between markers; `bin/journey` rewrites only those regions and the drawings in `docs/journey/`.
- Its inputs are the GitHub API (or recorded answers), `docs/journey/usage.jsonl` and the page's own Mermaid timeline. Input it does not accept refuses the whole run.
- Every figure is marked `counted`, `measured` or `estimated`, and measured and estimated tokens are never added.
- The page ends with one collapsed section, "About these numbers", for the reader; the exact rules are on this page.
- `bin/pages` builds the published site, the journey page included, and refuses any path that could lead a write into a source.

## The command

`bin/journey` regenerates the numbers, tables and charts of `docs/journey.md` and draws its charts and timeline as SVG files in `docs/journey/`. The classes live in `tests/JourneyPage/` (namespace `Intakt\Tests\JourneyPage`), beside the tests that run them, like `bin/journey-alarm`; they are tooling, not application code.

## Inputs

- The GitHub API, read when the command runs: milestones, issues and pull requests of `GITHUB_REPOSITORY` (`<owner>/<name>`), each with `gh api repos/<owner>/<name>/<resource>?state=all&per_page=100 --paginate --slurp` (`GhCliApi`). `gh` takes its token from `GH_TOKEN` or `GITHUB_TOKEN`; without one the command exits 1 before any call. Pull requests are read from the pulls resource and skipped in the issues list. `GitHubReader` validates each answer (a list of pages of objects, a known state, a date that parses, an issue with a `created_at`, a closed issue with a `closed_at`) and refuses anything else with exit 1.
- An issue closed as a duplicate is skipped, so no count, table or chart holds it.
- `--recorded=<folder>` reads `milestones.json`, `issues.json` and `pulls.json` from a folder instead (`RecordedApi`): the same `--slurp` shape, no network and no credentials. The tests use `tests/JourneyPage/Fixtures/api/` and `tests/JourneyPage/Fixtures/api-later/`.
- `docs/journey/usage.jsonl`: JSON lines `{"day","vendor","account","lane","tokens","reserved"}`: `tokens` is what the providers' usage answers reported, `reserved` the reservations of steps that were killed before they reported usage, kept apart because one is measured and the other estimated.
  - `UsageReader` refuses a line that does not hold exactly these six fields, in any order, so a limit, a reset time or a quota never passes through, and a line without `reserved` is never read as having none.
  - It also refuses `tokens` or `reserved` that is not a whole number of zero or more, an empty text field, and a `day` that is not a real `YYYY-MM-DD` date.
  - A vendor (`claude`, `gpt`), account (`claude-1`, `claude-2`, `claude-api`, `gpt-1`) or lane (`build`, `review`) outside the backed enums `UsageVendor`, `UsageAccount` and `UsageLane` is refused too.
  - The file names an account only by these fixed values, never by an email or a plan. The only account a generated region names is the Claude API key (`account-days`).
- The page's own Mermaid block that starts with `timeline` (`MermaidTimeline`): `title`, `section` and `<period> : <event> : <event>` lines, and lines starting with `:` that add events to the period above. Events are split at a colon with spaces around it, so `18:00` stays in one event. A page without exactly one such block, a period before the first section, or a line of another form refuses the whole run.

## Outputs

Only the lines between `<!-- journey:begin NAME -->` and `<!-- journey:end NAME -->` change (`MarkedRegions`), and each region starts with an empty line, because the published site's kramdown prints a table directly under a comment as plain text; everything else on the page stays byte for byte, the Mermaid timeline block included. A name with no marker or more than one, or an end marker before its begin, refuses the whole run and writes nothing.

The story comes first and the numbers second: a hand-written opening, the `this-week` region, the chapters under "The story so far", then the other regions with the timeline before the milestone table, then "What we learned" and "About these numbers". The opening, the chapters and these last two sections stand outside the markers, so no run adds or changes one.

"About these numbers" is the last section: a visible heading, so links to it work, over exactly one `<details markdown="1">` block (`JourneyLayoutTest`). It says in short paragraphs what each kind of number counts, how tokens and accounts are counted, which numbers are a hand-written snapshot and how the page is made.

A counting rule goes there or on this page, not between the regions. Two sentences stay beside their figures: whose tokens GPT's reviews before 2026-11-04 count as, with a link to the section, and M6's change of name.

A chapter is a few short paragraphs around one moment. It names the team member that acted, or whose job it was, and links the [team page](https://shinyredapples.github.io/intakt/team.html). The last chapter is the current milestone's and says what closes it; the text under the milestone table links to it.

Each chapter opens with exactly one picture: one line under the heading with a `<picture>`, its dark file in the `<source>`, its light file in the `<img>`, an alt text and a width. Both files lie in `docs/pages/assets/`, so GitHub shows them from the repository and the site from its `assets/`. `JourneyPicturesTest` checks this, and that the page shows at most three charts.

A picture is a team character, the octopus or a screenshot of the dashboard at that moment. Only the octopus's eyes follow its baton; every other character on the page looks at the viewer, so a drawing that looks elsewhere (today the Tech lead, the Maintainer, the Designer and the AI engineer) is not used.

A chapter is added when a milestone closes or a first happens, through an issue like any other docs change. An event that also belongs in the timeline gets a line in the Mermaid block, and the next run draws `timeline.svg` from it.

`JourneyDailyClaimsTest` needs at least one hand-written daily token claim on the page, in the form `<MM-DD>: ... <n>M measured tokens` within one sentence, and checks each one against `usage.jsonl`. Today it stands under "What we learned".

Every count runs to the end of the clock's UTC day: `JourneyPage` leaves out a merge or an issue recorded after it, and an issue closed after it counts as open (`Moments::before()`, `Issue::before()`).

- `this-week` (`ThisWeek`), under the opening: the counts since Monday 00:00 UTC, up to the clock's UTC day: pull requests merged (and those of the whole week before), issues opened, issues closed (done or dropped) and issues open. It ends with the first milestone by due date that has an open issue and that milestone's done and open counts, left out when no milestone has one. `ForgeText` writes the title as literal text, as in the milestone table.
- `token-totals` (`TokenTotals`): the measured total from the first to the last day in `usage.jsonl`, split by vendor and lane, then the same up to 2026-11-21, the last full day before the hackathon deadline, when the file holds days on both sides of that cutoff. The second sentence names the cutoff and, apart from it, the first and last day with recorded usage up to it. Reserved tokens follow as `estimated`.
- `account-days` (`AccountDays`), above the tokens-per-merge chart: the measured tokens of the Claude API key and those GPT spent on building, each with the first and the last day that has measured tokens. A day that holds only reserved tokens moves neither day, and a sentence without measured tokens is left out. When both are left out, the region says no measured tokens of either are recorded yet.
- `issue-totals` (`IssueTotals`), above the issue chart: the issues opened from the first one's day to the clock's UTC day, split into done, dropped and open. It counts the same issues as the glance table and the issue chart, so the numbers agree: done and dropped together are the closed issues of the chart's last row.
- `glance` (`GlanceTable`): first merged pull request, pull requests merged (to today's date from the clock), issues closed (done, and dropped for closed as not planned), busiest day by merges (the earliest on a tie) and tokens per merged pull request. A first commit, a first release and first-pass approvals have no source among the inputs, so the table has no such rows.
  - Each figure is followed by its `FigureKind` marker through `Figures::marked()` (both in `Intakt\Core\Platform\Contract`): the merge and issue counts `counted`, the token figures `measured`.
  - Tokens per merged pull request is the measured total (`Usage::total()`) divided by the merges counted for the usage file (`CountedMerges`), so both cover the same days. It reads `<ratio> measured (<total> measured tokens over <merges> counted merges, both from <first day> to <last day>)`, so the ratio of a measured to a counted figure never stands alone.
  - When the usage file holds reserved tokens (`Usage::reserved()`), the parentheses end with `; not included: <reserved> estimated tokens reserved for killed steps`, so the estimated part stands beside the measured one and is never added to it.
  - One line under the table names each kind's source (`FigureSource`): `Counted: from the pull requests and issues the GitHub API lists. Measured: ` and `TokenCharts::USAGE`, then, with reserved tokens, `Estimated: ` and `TokenCharts::RESERVED`. A last sentence repeats the days of the token figures and says to which day the other counts run.
- `milestones`: one row per milestone ordered by due date (none last): title, goal (its description), due date, the day of the last issue closed as done (`open` while an issue is open, `none` when no issue is open and none was closed as done), and done / open counts under the column `Done / open (counted)`. The table is followed by the line `Counted: from the issues the GitHub API lists, by each issue's milestone.` (`FigureSource`). Dates are `MM-DD`, with the year for any other than 2026. A title or goal is written as literal text, so text from the forge can open no comment, write no journey marker and add no Markdown: it is trimmed, each line break (`\r\n`, `\r` or `\n`) becomes one space, every ASCII punctuation character kramdown reads as Markdown (`` \ ` * _ { } [ ] ( ) # + - . ! : | " ' $ > ``) gets a backslash in one pass (the backslash itself included, so nothing is escaped twice), and then, in one more pass, `&` is written `&amp;` (so no entity in the text renders), `<` is written `&lt;` and `~` is written `&#126;` (so `~~` cannot strike text through).
- One region per chart (`ChartRegion`): the image `![<title> (<kind>)](journey/<name>.svg)`, then a line `<Kind>: <source>.` from the chart's `FigureSource` (its `FigureKind` and where its series come from, never `FigureKind::source()`, which names Intakt's ledger), then a `<details markdown="1">` block with the same numbers as a table (one row per week, named by its last day under `Week to`, `none` without a value) whose series columns read `<series> (<kind>)`, so the chart never depends on color or sight alone.

All three charts are weekly: a week runs from Monday to Sunday (UTC), and `JourneyDates::weekEnds()` gives each Sunday and then the last day itself.

| Region and file | Chart | Weeks | Series | Kind |
|---|---|---|---|---|
| `merges-per-week` (`WeeklyMerges`) | grouped bars (`GroupedBarSvg`) | from the week of the first merge to the clock's UTC day | the pull requests merged in the week, 0 in a week without a merge | counted |
| `tokens-per-merge` (`TokenCharts`) | line (`LineSvg`) | from the week of the first day in the usage file to the last day in it | the week's measured tokens (the `tokens` field, never `reserved`) divided by the pull requests merged in the week as counted per day for this usage file, none in a week without a merge | measured (tokens over counted merges) |
| `issues-closed-and-open` (`IssueChart`) | grouped bars (`GroupedBarSvg`) | from the week of the first issue to the day of the last issue created or closed | issues closed so far (done or dropped), and issues still open: created minus closed up to the end of that day | counted |

The merges per usage day are counted once for each version of the usage file (`CountedMerges`): the `tokens-per-merge` region ends with the line `<!-- merges counted for usage sha256:<SHA-256 of usage.jsonl>: <YYYY-MM-DD>=<merges> ... -->`, inside its markers, and while the SHA-256 of `usage.jsonl` matches that line, a rerun takes the counts from it instead of counting the merges again.

A changed usage file, or a line that does not read as counts, counts them again from the API and writes the line anew. A count reads as one only as a whole number from 1 to 999,999,999 without a leading zero, so a line edited to a count of zero does not read as counts either.

So with an unchanged `usage.jsonl` the token chart and its table stay byte for byte the same, even after another merge on one of its days; the issue chart ends on the last event, not on today, so a rerun on a later day with the same issues draws the same chart.

The merges chart ends on today, so a rerun on a later day names its last week by that day and adds a week once a new one began.

The drawings follow the look of the charts first drawn by hand for the page (`ChartCanvas`):

- a 920 pixel wide surface `#fcfcfb`, four gridlines up to a round top (1, 2, 4, 5 or 10 times a power of ten, `YScale`), labelled in `k` or `M` only above 1,000, and at most nine day labels;
- bars with a 4 pixel rounded top and a 2 pixel surface gap between the bars of a week (at most a quarter of a bar's share of the week, so a long chart keeps a width for each bar);
- a 2 pixel line whose last value is labelled in the space kept free at its right and whose values without a neighboring value are drawn as dots;
- a legend for two or more series;
- `role="img"` with an `aria-label` and a `<title>`, both the chart's title followed by its kind in parentheses (`DailyChart::caption()`), which the `<summary>` of its table uses too.

Series colors come from the fixed order of `ChartPalette` (`#2a78d6`, `#eb6834`, `#1baf7a`, `#eda100`), given by the series' place in the chart and never cycled: a fifth series refuses the run.

`ChartPaletteTest` checks that every two of these colors stay at least 8 apart in OKLab (times 100) for typical vision and for simulated protanopia, deuteranopia and tritanopia (the full-severity matrices of Machado, Oliveira and Fernandes, 2009). Coordinates are written with at most two decimals, so a rerun writes the same bytes.

`TimelineSvg` draws the Mermaid timeline as `docs/journey/timeline.svg` for GitHub Pages, whose Jekyll does not render Mermaid: the title, each section with a rule, and each period with one event per line. github.com keeps rendering the Mermaid block itself; `docs/journey.md` does not reference `timeline.svg`, only the Pages copy below does.

The command computes everything before it writes, then writes each SVG and last `docs/journey.md`, only the files whose content changed, and prints `<path> regenerated` for each. When nothing changed it prints `docs/journey.md and its drawings are current` and writes nothing, so a rerun with the same inputs leaves every file alone. A file it cannot write exits 1 with `cannot write <path>`, before the page is written.

## Behind the timeline: capacity and CI

The timeline on the page names most of these changes to the build loop in a few words. This table keeps the reasons. All dates are in 2026, and its numbers are counted.

| Date | Change | Why |
|---|---|---|
| 10-24 | second build slot | two issues build at once |
| 10-26 | CI on GitHub-hosted runners, with pinned actions and Dependabot | a gate on every pull request from day two |
| 10-28 | persistence tests on MySQL, MariaDB and PostgreSQL | the ledger must work on all three |
| 10-29 | CI code runs as an unprivileged user in a built image, without a Docker socket | the code of a pull request is untrusted |
| 10-30 | disposable self-hosted CI runners | job containers that are thrown away after each job |
| 10-31 | a pool of AI accounts, and GPT as a stand-in reviewer | one account held up the whole loop |
| 11-02 | FrankenPHP in the CI image | the live dashboard's tests could not run, which stalled the critical path |
| 11-02 | third build slot | capacity went unused |
| 11-03 | GPT reviews every head, next to Claude | every head gets a second vendor's review |
| 11-04 | an API key as overflow | paid capacity only after the subscriptions |
| 11-10 | CI on Ubicloud runners | CI no longer competes with the build loop |
| 11-12 | second review worker | builders stood idle 158 times in one day, waiting for a review |
| 11-12 | Composer cache restored from the Actions cache | 25 failures with a withheld log were downloads on an empty cache, not tests |
| 11-12 | the head's CI run is the build's check | local check runs slowed each other down |
| 11-13 | build slots 4 and 5, third review worker | 118 ready issues waited |

## The Pages site

`bin/pages <folder> [--recorded=<folder>]` writes the Jekyll source of the whole GitHub Pages site into `<folder>` (made when missing). It runs `bin/highlights`, then `bin/journey` with the `--recorded` option passed through unchanged, each as `PHP_BINARY` with its output passed on; when one exits non-zero, `bin/pages` exits 1 without running the next and without writing into `<folder>`. Then it writes:

- `index.html`, the other pages and `assets/<path>`: the front page `docs/pages/index.html`, every other `docs/pages/*.html` page (`team.html` keeps its name: blog posts link it) and every file under `docs/pages/assets/` at the same relative path, each page with versioned links (below). The pages are listed from the folder itself, not by a pattern, so brackets in the checkout path do not hide one. Each page loads `assets/theme.js` in its head before the stylesheet, so the theme is set before first paint.
- `highlights/index.md`: `docs/highlights.md` with one line after its title that links the journey page relatively (`[the journey](../journey/)`), then, when `issue-states.json` in `--recorded` supplies usable states (at least one entry with an integer `number` and a `state` of `open` or `closed`), the settled row statuses and the one-sentence rule ([The published highlights page](highlights-page.md)).
- `journey/index.md`: `docs/journey.md` with three changes, so everything it shows resolves from `/journey/`:
  - Charts: every `](journey/` becomes `](`. This is correct only because the page links nothing under `journey/` except the `*.svg` drawings copied beside it, which `PagesCommandTest` checks on the repository's page.
  - Chapter pictures: every `"pages/assets/` becomes `"../assets/`, the site's copy of `docs/pages/assets/`. This is correct only because the page names `pages/` nowhere but in the quoted paths of its pictures, which `JourneyPicturesTest` checks.
  - Timeline: the Mermaid block (matched by `MermaidTimeline::BLOCK`) becomes `![Timeline](timeline.svg)`.
- `journey/<name>.svg`: a copy of every `docs/journey/*.svg`.

Top bar: the front page and the team page share the bar in `assets/site.css`. Its links (Team or Home, Journey, GitHub) and the 44 px theme button show at every width; no rule hides a link. At phone width (390 px measured) the logo and the links do not fit one row, so `.bar .top` and its `nav` wrap (`flex-wrap: wrap`) and the links sit on a second row, right-aligned, without horizontal scrolling (`TeamPageTest`).

Team page layout: every `.member` card sets `align-content: start`, so in a row whose other card is taller the text stays under the heading instead of spreading down the card. The octopus conductor is one ordinary card like the other nine (no spanning rule): two columns from 760 px, five balanced rows, and one column below that.

Versioned links: in the published pages only, a `<script>` `src` or a `<link rel="stylesheet">` `href` that names a copied file under `assets/` gets `?v=` and the first 8 hex digits of the SHA-256 of that file, for example `assets/site.css?v=1a2b3c4d`. Only a quoted value that is exactly `assets/<file>` changes; a bare value, a leading `./`, a query or a fragment stays as written. The `rel` value may be quoted or bare (`rel=stylesheet`).

Comments, `<style>`, `<textarea>`, `<title>` and similar text elements, script bodies, links that are not stylesheets and tags such as `<script-widget>` are left alone. The page is read one tag or run of text at a time, each pattern possessive, so a long inline stylesheet or script costs no PCRE stack (JIT included).

Inline SVG and MathML, from `<svg>` or `<math>` to the closing tag of the outermost one, are foreign content: nothing in them is rewritten, `<style>` and `<script>` in them are plain elements, and a CDATA section runs to `]]>` (or the page's end), so `<svg><style><![CDATA[ </style> ]]></style></svg>` ends nowhere early. Outside foreign content `<![CDATA[` is no section, so it neither hides a link nor crosses a script's end tag.

Every other start or end tag whose name begins with a letter is skipped with its quoted values, so a tag written inside such an attribute value stays as written. Inside an inline SVG a self-closing `<title/>` is such a plain tag. In HTML a slash before the `>` of a text element is ignored, as browsers do, so `<textarea data-path=/docs/>` still opens text. An attribute may follow a quoted value without a space (`rel="stylesheet"href=...`).

A text element's opening tag is read with its quoted values before its closing tag is looked for, so `<textarea data-example="</textarea>">` does not end the text. An unclosed `<script>` or text element makes the rest of the page count as its body, so the tags after it are left alone.

`PageLinks` (in `tests/JourneyPage/`) does this rewriting, and `PageLinksTest` checks its cases in process. If a match or replacement fails (a PCRE limit, for example on a huge attribute value or script body), `bin/pages` exits 1 with the PCRE error before running the generators and before writing the site, so no page is published with a plain link.

It refuses a `<folder>` that is `docs/pages` or lies inside it, however the path is written, before running anything, because the versioned pages would overwrite the tracked sources.

Besides the canonical paths, it compares the device and inode of `docs/pages` with those of the folder and every existing folder above it, so a second spelling on a case-insensitive file system (`docs/Pages` on macOS APFS) or a bind mount is refused too. A `<folder>` of only slashes, the root folder, is refused before anything runs.

It also refuses, before running anything, a `<folder>` holding `://`, a stream URL such as `file://` that `realpath()` cannot resolve, and a `<folder>` that is empty or holds a `.` or `..` part, which could hide a symlink until `mkdir()` normalizes the path.

Before writing anything, it refuses a destination path that is or passes through a symlink, dangling links too: the folder and every folder above it, from the first part as given, and each part below it, because a link could lead the write to a source.

It also refuses a source that is a symlink or resolves to a path at or inside the folder (`docs/pages/index.html` linked to `site/index.html`, for example), because the build would then read what it writes. When the folder exists, its device and inode are compared with those of each source and every folder above it, so another spelling of the folder is caught as well.

Both checks run before the generators and again after them, so a refused folder leaves `docs/` as it was. Before the generators it also refuses a symlink, dangling or not, at `docs/highlights.md`, `docs/journey.md`, `docs/journey/` or a `*.svg` in it, and such a file with a link count above 1 (a hard link), because `bin/highlights` or `bin/journey` would write through it, onto a page source for example.

It writes each file to a temporary file in the same folder and renames it into place, so a hard link at a destination (to a source, to the recorded `issue-states.json` or to another file of the site) is replaced, never written through.

GitHub Pages sends `cache-control: max-age=600`, so without the version a browser could style a new page with its cached old stylesheet.

The assets themselves are copied unchanged. Other links (the favicon, images, links outside `assets/`) and the sources in `docs/pages/` stay plain. Identical assets give identical links, so a rerun still prints `site is current`.

Like `bin/journey`, it writes only the files whose content changed, printing `<folder>/<path> written` for each, or `site is current` when nothing changed. It removes nothing: a drawing removed from `docs/journey/` stays in `<folder>/journey/` when the command runs again into the same folder; a build into a fresh folder is not affected. Before writing anything, it exits 1 when a source file cannot be read, naming the file, and when `<folder>` holds a root `index.md` from the old layout, which the front page replaces. Outside `<folder>` it writes only what `bin/highlights` and `bin/journey` regenerate under `docs/`. `tests/JourneyPage/PagesCommandTest.php` runs it on the recorded answers and the usage fixture. The `build` job of `.github/workflows/highlights.yml` runs `bin/journey-record _journey-api` on the runner with its own token (`issues: read`, `pull-requests: read`), then `bin/pages /page --recorded=/workspace/_journey-api` in the CI image, so the journey page is published at `/journey/` beside the highlights.

The workflow runs on a push to main that changes one of its listed `paths` (`docs/journey.md`, `docs/journey/**` and `bin/journey` among them), daily, and by hand.

`bin/journey-record <folder>` is a POSIX `sh` script for the CI runner: the CI image has no `gh`, and the token stays out of the container. For `milestones`, `issues` and `pulls` (the cases of `JourneyResource`; `JourneyRecordCommandTest` checks that the script asks for each `JourneyResource::path()`) it runs `gh api repos/$GITHUB_REPOSITORY/<resource>?state=all&per_page=100 --paginate --slurp` into a hidden draft folder inside `<folder>`, and only after all three succeeded moves them to `<folder>/<resource>.json`, the files `RecordedApi` reads. An empty `GITHUB_REPOSITORY` exits 1 before any call; a failing `gh` exits 1 and the draft folder is removed, so no new file is left and earlier recordings stay as they were; a missing folder argument exits 2. After the move it removes any earlier `<folder>/issue-states.json` and writes a new one with `jq` (`[.[][] | objects | {number, state}]` over `issues.json`, through the draft folder) for the highlights statuses of `bin/pages` (`IssueStates::FILE`); a failing `jq` prints a warning, leaves no state file and still exits 0, so the journey page is never lost to it. When the earlier path cannot be removed and is still a regular file, it exits 1 with `stale states would be published` (`issues.json` and the other two files are already in place), so no run that exits 0 leaves a readable earlier state file. When the path is a folder named `issue-states.json`, it prints a warning, leaves the path as it is, skips `jq` and still exits 0. `bin/pages` settles statuses, and shows the rule sentence, only when the file supplies usable states: a missing, empty or invalid file keeps the written statuses and omits the rule. It prints no environment value, the token included.
