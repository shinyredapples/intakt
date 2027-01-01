# Protected paths of a head

## In short

Intakt reads the whole change of a head, and each of its commits, and lists the paths the owner's config protects. What it cannot read counts as protected.

The owner is asked about such a head, and the landing step refuses it. Paths on one of the two [hard floors](#the-hard-floors) are a decision of their own: the owner's approval of them carries to a rework that leaves every one of those files as it was.

## Who asks

Which protected paths a head touches (plan task T54, design: [Merge](../design/05-architecture/08-merge.md)). `ListProtectedChanges` in `src/Core/Git/UseCase/ListProtectedChanges/` answers it for a repository whose `HEAD` names main (the project's bare mirror), a head given as a full commit id of either object format, and a project's `ProtectedPaths`; `php bin/console intakt:protected:list <project> <head>` runs it on the project's mirror.

Other modules ask through `Contract/ProtectedHeads::of(project, head)`, implemented by `UseCase/ListProtectedChanges/ProtectedHeadsOfMirrors`, which the command uses too (`checked()`, which throws the refusals); `of()` answers a refused project name, head or list entry as `ProtectedChanges::unreadable()` (`Contract/ProtectedChanges`), so a refusal counts as protected. It reads the mirror as it stands and does not update it, so a head the mirror does not hold yet is unreadable.

`Contract/DecisionHeads::of(project, head, newest main in it)` also gives a digest of the head's protected diff (`ListProtectedChanges::diffOf()`) beside its dependency decision, for [the question on the first head](handed-to-intakt.md#intakts-review-counts) that shows one. The forge names that newest main (`HeadBases::newestMainIn()`): while the mirror's main lacks that commit the head stays unread, because main's own changes would count as the head's.

`ListProtectedChanges::againstMain()` makes that check and reads main once, as a `ComparedHead`; both the protected diff and the dependency decision use that commit, so a mirror update meanwhile changes neither.

The digest covers git's record (modes and object ids) of each protected path on no [hard floor](#the-hard-floors) against every merge base, so it compares whole files. When main and the head both edited one protected file, a clean merge of main gives another digest.

With the same paths, none of them redacted, it stays [the same decision](handed-to-intakt.md#intakts-review-counts), and nobody is asked again until the owner sends such a merge back or withdraws an approval there. A path changed and put back stays listed, without the contents it had in between.

`ofLanding(landing)` asks the same about a `BranchMerge`, but compares with the main commit the landing names instead of the mirror's own main. A landing fetches main without moving the mirror's ref, so a mirror that trails main would list changes of others as the head's. A main commit that is malformed or not in the mirror is unreadable too.

Two callers ask:

- the owner ask on an approved head of a pull request handed to Intakt, through `of()` ([Pull requests handed to Intakt](handed-to-intakt.md#intakts-review-counts));
- the landing step, through `ofLanding()`, which refuses a protected or unreadable head as `protected_paths` ([Merge](merge.md#the-landing-step)), also one the owner approved: landing it is T64. It asks before it merges main in, about the head and the prepared merge, and again about the recorded merge once its CI is green, right before main moves. So a path the owner protected while CI ran counts too.

## The list is owner config

Each project's list is the key `projects.<name>.protected_paths` of the owner's config file (`config/intakt.yaml`, or the file `INTAKT_CONFIG` names), never a file of the repository, so a change cannot edit the list that judges it. The entries of `approval_floors` ([below](#the-hard-floors)) join it, each once.

`config/packages/ai.php` takes both keys off each project and processes them with `Infrastructure/ProtectedPathsConfiguration` into the parameters `intakt.git.protected_paths` and `intakt.git.approval_floors` (`GitServices`). Both are keyed by project, with an entry only for a project that has one of the keys; the command uses an empty list for a project without one.

The configuration validates every entry by building `Domain/ProtectedPaths`, so a malformed entry fails at boot with the rule the check applies: an entry is relative, has no empty, `.` or `..` part and at most one trailing slash. An entry covers the path it names and every path below it, compared byte for byte (case included).

`.gitmodules` at the root and every submodule entry (mode `160000` on either side of a diff record) count as protected without an entry. The rules by which Intakt would approve a protected change itself are not built.

## The hard floors

`projects.<name>.approval_floors` holds one path list for each of the two floors of the design, `approval_system` and `permissions` (secrets and permissions), the values of `Contract/ApprovalFloor`. An entry follows the rules above. A path is on a floor only when a list names it, so a submodule or `.gitmodules` without an entry is on none. Workflows are not scanned for a floor.

`ListProtectedChanges::diffOf()` gives the floor paths of a head as a `FloorDecision`: a `FloorHit` for each path with every floor it is on, and an identity. The identity is a digest of those floors, the paths and each path's mode and object in the head's own tree (`ls-tree`); a path the head deleted or renamed away has none.

So a rework keeps the identity, and the owner's approval with it, when it hits the same floors on the same paths and leaves each file as it was, whatever else it changes. Another floor or path, other bytes, another mode, a deletion or a rename gives a new identity. The order of the lists does not matter.

`Contract/UnchangedFloorPaths::of()` compares the same file entries between two commits, for the request of a [held push](workflow-risk-scan.md#the-unchanged-floor-files). It only informs: what it cannot read gives no path.

`ProtectedHeads::of()` names the floors of each path too (`ProtectedChanges::$floors`), for the request that lists all protected paths; `ofLanding()` does not. Tests: `DecisionHeadsOfMirrorsTest`, `ProtectedHeadsOfMirrorsTest`.

## What counts as the change

```mermaid
flowchart LR
    H[head] --> W["whole change: diff of each merge base with main against the head"]
    H --> C["each commit the head reaches and main does not"]
    C --> PA["diff against each parent (the empty tree for a root commit)"]
    PA --> M["keep the paths where the commit differs from the current main"]
    W --> U[union of paths]
    M -->|every other question| U
    M -->|a landing| B["keep the paths where the commit also differs from a merge base of its own with main"]
    B --> U
    U --> L["ProtectedPaths::touchedBy: sorted, each path once"]
```

`ChangedPaths` reads, all through `HardenedGit::callInBareRepository()` (`--git-dir=<repository> --bare`, no work tree):

- for a landing, main as the commit the landing names, which must be a commit of the repository (`cat-file -t`);
- for every other head, main from `symbolic-ref --quiet HEAD`, which must name a branch under `refs/heads/`, resolved once to a commit id with `rev-parse --verify --quiet <branch>^{commit}` (unreadable when the branch names no commit); every later call names that id, never the branch, so a main that moves while the check runs (a mirror update) is compared against the same commit throughout;
- that the head is a commit (`cat-file -t`), so an annotated tag's id is refused;
- that the history is complete (`rev-parse --is-shallow-repository` prints `false`), because a shallow history lacks the commits that would show a protected change undone later;
- the whole change: `merge-base --all <main> <head>`, and for each base `diff-tree -r -z --raw --no-renames --ignore-submodules=none <base> <head>`. Every base of a criss-cross history counts, so no choice of one hides a change. Without a common ancestor (`merge-base` exits with 1 and prints nothing), the base is the empty tree (`hash-object -t tree --stdin`, which names it in the repository's object format), so every path of the head counts;
- each commit: `rev-list --parents <head> --not <main>`, the commits the head reaches and main does not, a merge's second parents included, and for each one the same `diff-tree` against each of its parents, a root commit against the empty tree. Of those paths, a commit keeps only the ones where `diff-tree <main> <commit>` shows it differs from the current main: a path it holds exactly as main does adds nothing to main, so a merge of main does not list what main added, while a crafted merge that reverts a file to an old main still differs and is listed, even when a later merge puts the file back.

For a head on a hard floor, `diffOf()` also reads `ls-tree -r -z --full-tree <head>`, the whole tree, because git would read a path given to it as a pattern. A record of another shape leaves the head unread.

A landing asks one thing more of each commit (`ofEachCommitSinceItsMergeBase()`): a path stays only where the commit also differs from at least one of its own merge bases with the landing's main.

Without this, a branch that merged main earlier is refused once others change the same protected file on main again. The older merge stays in the branch's history and no longer equals main, and merging the newer main does not take it out. It still equals the main it merged, which is its merge base. A crafted merge that reverts a file to an older main than the branch holds differs from that base and stays listed.

`of()` leaves this step out, so the owner ask and `intakt:protected:list` still list such a file.

The whole change catches a crafted merge (first parent the branch, second an old main commit) that reverts or deletes a protected file, which a list of the branch's own commits never shows; the per-commit lists catch a protected change that a later commit undoes, which leaves no trace in the whole change. `--no-renames` lists both sides of a move, so a file moved out of a protected folder is listed under its old path; `--ignore-submodules=none` beats a `diff.ignoreSubmodules` or `submodule.<name>.ignore` of the repository; `-z` hands every path over as it is, newlines included.

`Contract/LandingPaths::of(landing)` (`LandingPathsOfMirrors`) is no protection check: for a [due catch-up review](review-rounds.md) it lists every path between the main commit a landing left and the commit that landed, with one such `diff-tree`. What it cannot read is a `LandingPathsNotRead`, never an empty list.

## Unreadable counts as protected

`Domain/ChangedPath::listFrom()` parses the raw records (two modes, two object ids, one status letter of `ADMTUX`, then one path) and refuses anything else with `ChangeNotRead`. A failed git call, one that cannot start or times out (a Symfony Process exception, turned into `ChangeNotRead`), a malformed record, a missing or non-folder repository, a `HEAD` that names no branch, a main branch that names no commit, a head that is not a commit, a shallow history, a missing object and an `info/attributes` file (`RepositoryAttributesRefused`) all end in `ProtectedChanges::unreadable()` with the reason; `touchesProtectedPaths()` is then true. A head that is not a full commit id is refused with `CommitNameRefused`, since a ref name could move while the check runs.

## The command

`intakt:protected:list <project> <head>` resolves the mirror with `Mirrors::pathOf()` and prints `protected <path>` per path, `unreadable <reason>` when the change could not be read, and `touches protected paths: yes|no`; it exits with 0 for any completed check and with 1 for a refused head or project name. Control characters and backslashes in a path are printed escaped (`addcslashes`), so a file name with a newline cannot forge a line.
