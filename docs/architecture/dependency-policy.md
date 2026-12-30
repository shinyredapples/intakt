# Dependency policy

## In short

The PHP language plugin decides whether a head's change to `composer.json` and `composer.lock` is routine or needs the owner. A new package is routine only from a trusted vendor (`symfony`, `doctrine` by default), of a listed type, from that vendor's own GitHub repository at the commit its release tag names upstream, with no binaries, no Composer plugin and no autoload files or classmap.

Any change to Composer's own settings, a removed package and a file that cannot be read need the owner. `intakt:dependencies:decide <project> <head>` reads the files at each merge base of the head with main, never at main's tip, and prints the decision. The watcher asks the owner about such a change on the first head that shows it, and landing refuses the head until the owner approved it ([Handed to Intakt](handed-to-intakt.md)).

Whether a head's change to its dependencies is routine or needs the owner (plan task T52, design: [Merge, mechanical checks](../design/05-architecture/08-merge.md#mechanical-checks)). The policy belongs to the `language` plugin kind; the PHP plugin decides Composer's `composer.json` and `composer.lock`.

The container wires the PHP plugin as the `Language` contract, with the owner's rules and the tag lookup over git; `php bin/console intakt:dependencies:decide <project> <head>` runs it on the project's mirror.

`DecisionHeads` reads it together with the protected diff of a head ([Protected paths](protected-paths.md)), for a pull request handed to Intakt: the owner is asked about a change the policy sends to them, and the head does not land without their approval (T64). Nothing merges a routine change by itself yet (T62). The checks against OSV.dev and deps.dev (advisories, release age) are T77.

## Modules

- `src/Plugin/Language/Contract/`: the `Language` interface (`dependencyFiles()`, the files the policy reads from the repository's root, each a `DependencyPath`, and `decideDependencies($bases, $new)`, one decision about the head's files against those of every merge base), `DependencyFiles` (a list of `DependencyFile`s, each a path and its contents, one per path; a missing file is left out, so `of()` reads it as null and an empty file as an empty string).
- `DependencyDecision`, in the same folder (the `DependencyFinding`s, each a subject and a reason, and the new packages as `NewPackage`s, each a name, listed once and sorted by name; `needsOwner()` is true when there is a finding).
- `DependencyDecision::$identity` names the whole dependency change; [Identity of a change](#identity-of-a-change) says what it covers and when there is none.
- `src/Plugin/PhpLanguage/`: `Infrastructure/PhpLanguage`, the only implementation, so the container autowires it; `Domain/ComposerPolicy` and its rules, with `Domain/UpstreamTags`, the interface that answers which commit a release tag names (the policy test uses a recorded fake); `Infrastructure/GitUpstreamTags`, which reads a tag with `git ls-remote`; `Infrastructure/ComposerPolicyConfiguration`, the owner's settings.
- `src/Core/Git/UseCase/DecideDependencyChange/`: `DecideDependencyChange` reads the plugin's files at the head and at each merge base of the head with main (`RevisionFiles`: `ls-tree -z`, then `cat-file blob`, through `HardenedGit`). It asks the plugin once, with the files of all bases, read one by one; the plugin combines its comparisons, so a criss-cross history hides nothing.
- Main, the merge bases (the empty tree without a common ancestor), the full-commit-id rule and the refusal of a shallow mirror are those of [protected paths](protected-paths.md) (`ChangedPaths`).

## Identity of a change

`DependencyDecision::$identity` stays the same while the same dependency change would reach main, so an answer to it can carry to a later head. `ComposerChangeDigest` makes it from each changed entry with its value at the merge base and at the head. Keeping 1.1 is an update of 1.0, but a downgrade once main has 1.2, so the two get different identities.

A file that is there and makes no sense gets an identity too, because reading it again never helps:

- one that cannot be parsed is named by both files at the merge base and at the head;
- one that is no regular file, such as a symbolic link, is named by the head commit and its merge bases. The link can lead to any file, and that file can change while the link stays the same, so every new head is a new question.

A failed read has no identity: a git call that fails or times out, a commit the mirror lacks, a shallow mirror, a tag that could not be looked up, or a time limit that was reached.

## The old side is the merge base

The old files are read at the merge base, never at main's tip: a branch behind main that adds one package is asked about that package alone, and what main added since is not listed as removed (`DecideDependencyChangeTest`).

## Rules

`ComposerState` reads both files at one revision; a missing file reads as empty. Package names are compared in lower case.

- **Settings.** Every key of `composer.json` besides `require` and `require-dev` is one of Composer's own settings (`scripts`, `config` with `allow-plugins`, `repositories`, `autoload`, `minimum-stability`, `extra`, ...), and so is every key of `composer.lock` besides `_readme`, `content-hash`, `packages`, `packages-dev`, `stability-flags`, `platform`, `platform-dev` and `plugin-api-version` (which Composer rewrites or derives from the requirements). Any change to one needs the owner, named as `composer.json <key>` or `composer.lock <key>`.
- **Requirements** (`RequirementChanges`). A removed requirement needs the owner. A new one needs the owner unless its vendor is trusted (a platform requirement such as `ext-intl` has no vendor) and `composer.lock` locks it, so the package rules below check it. A move between `require` and `require-dev` is routine only for a trusted package that keeps its constraint. A constraint change is routine. A stability flag in a constraint (`@beta`, `@RC`, `@dev`, ...) is routine when the package had it already, or when the change adds the package and the flag is `@beta`, `@RC` or `@stable`; the lock file's `stability-flags` entry follows the same rule (5 and 10, RC and beta).
- **Locked packages** (`LockedPackageChanges`), transitive ones included. A removed package needs the owner, and so does a move between `packages` and `packages-dev` of a package whose vendor is not trusted. A new package is routine only when all of these hold:
  - its vendor is in `trusted_vendors` (otherwise nothing else is checked and nothing is looked up);
  - its type is in `package_types` and is not `composer-plugin` (a Composer plugin always needs the owner);
  - it has no `bin`, no `autoload.files` and no `autoload.classmap`;
  - it has no `include-path` entry (Composer prepends each to PHP's include path) and no `target-dir` (it could move the install outside `vendor/`; `null` reads as absent);
  - every other key of its entry is release data, which a release rewrites without loading other code (`LockedPackage::RELEASE_DATA`: name, version, time, requirements and what it says about itself), one of the places below, `type`, `bin`, `autoload`, `include-path`, `target-dir` or `extra` (read only by Composer plugins, which the owner allows one by one), or a `notification-url` of exactly `https://packagist.org/downloads/` (Composer posts the installed packages to it after an install); any other key (`scripts`, `autoload-dev`, `installation-source`, another `notification-url`, one Composer adds later) needs the owner, named `has the key "<key>", which the policy does not judge`;
  - each `autoload.psr-4` and `autoload.psr-0` namespace starts with the vendor's own top-level namespace (`Symfony\` for `symfony`, compared in lower case), and each of its folders is relative and has no `..` step (no `/`, `\`, drive or `scheme://` at the start); `exclude-from-classmap` is allowed, and any other autoload key, or autoload that is no map, needs the owner;
  - its source (a git `https://github.com/<owner>/<repository>.git` URL) and its dist (a GitHub `zipball/<commit>`) agree on one repository and one commit, at least one of them is present, and the owner is the package's vendor (so `doctrine/doctrine-bundle` from `doctrine/DoctrineBundle` passes);
  - the source has no key besides `type`, `url` and `reference`, the dist none besides those and `shasum`, and the entry has no `transport-options`: Composer downloads from a preferred `mirrors` entry before the checked URL, and transport options could send the download through a proxy;
  - its version is a release tag (no `dev-` branch, no `-dev`), and the upstream repository's tag names exactly that commit.
- An updated package (another version, `source`, `dist` or `transport-options`, or any key that is not release data, compared as written) is routine when every key of its entry besides the release data above and the places stays as written (`type`, `bin`, `autoload`, `include-path`, `target-dir`, `notification-url`, `extra` without its `branch-alias`, and any other key, so a key Composer adds later counts too), its source and dist still name one commit in the same repository under the rules above, and that commit is the upstream tag of its version. A changed key is named `its <key>, <key> changed`. `extra.branch-alias` is left out because it follows the version (`3.8-dev`, then `3.9-dev`), so Dependabot's updates stay routine. A package whose places cannot be checked (another host, mirrors) stays routine only while its entry is unchanged.

The tag check is needed because GitHub serves a commit pushed to any fork under the upstream repository's address too.

`UpstreamTags` answers with the commit a version's tag names; a tag that does not exist and a commit that differs need the owner. A tag that cannot be read (`UpstreamTagNotRead`) is no decision: the command names it as a finding, but the decision has no `identity`, so a caller can tell it from a decision and read the head again.

The lookups are bounded, because the watcher's pass will wait for them (T64). `TagLookups` gives each tag at most 10 seconds and all tags of one head at most 30, shared by its merge bases: the last lookup gets only what is left, and a tag already read is not asked for again. It stops after the first lookup that failed.

`DecideDependencyChange` starts no further merge base after 60 seconds. Both limits are measured on Symfony's `MonotonicClock`.

An update with more tags than fit into 30 seconds therefore has no identity on any read. It still needs the owner, who decides about the head itself.

`GitUpstreamTags` runs `git ls-remote <clone URL> refs/tags/<version> refs/tags/<version>^{}` through `NetworkGit::runOnce()` (one attempt of at most the seconds `TagLookups` gives it) and takes the peeled commit of an annotated tag; only exact ref names count.

The URL is the `https://github.com/<owner>/<repository>.git` that the policy builds from the checked owner and repository, never one copied from the lock file. Git runs with `--git-dir=/nonexistent`, so no repository config applies, in an empty folder of Intakt's own (`var/cache/<env>/upstream-tags`, created when missing) rather than the shared temp folder.

`HardenedGit::callOutsideRepositories()` sets `GIT_CEILING_DIRECTORIES` to that folder's parent and `GIT_DIR=/nonexistent`, both for the call and for its own `rev-parse` of the empty tree, because git splits the ceiling list at a colon and a parent path with one would otherwise let git find the repository above.

So no repository's config or `info/attributes` applies to the call or refuses it (Intakt's own checkout included) (`GitUpstreamTagsTest`, `HardenedGitTest`). A folder that cannot be created, a remote that cannot be read, a refused call and a git process that is signaled or times out all end as `UpstreamTagNotRead`.

A file that cannot be read needs the owner, with the reason: invalid JSON, no JSON object (an empty list `[]` included), `packages` or `packages-dev` that is no JSON list (`null` or an object keyed `"0"` included), a package without a name or version, a name locked or required twice (in any case, or in both groups), a constraint that is no string, `stability-flags` or a requirement section that is no map (`null` included, `[]` read as empty) or names a package by a number (JSON `"0"`, which PHP reads as an integer key), a requirement or `stability-flags` name that is neither a platform requirement (`php`, `php-*`, `ext-*`, `lib-*`, `composer`, `composer-*`) nor matches Composer's package-name rule in any case (`PackageName`), and a locked package name that does not match that rule (a platform name included): Composer installs a package to the vendor folder plus its name, so a new `symfony/../../src` at a real `symfony/uid` tag would be written outside `vendor/`.

## Owner config

The section `composer_policy` of the owner's config file (`config/intakt.yaml`, or the file `INTAKT_CONFIG` names) holds the rules for every project. `config/packages/ai.php` processes it with `Infrastructure/ComposerPolicyConfiguration` into the parameters `intakt.php_language.trusted_vendors` and `intakt.php_language.package_types` (`PhpLanguageServices`), which `PhpLanguage` takes: `trusted_vendors`, default `symfony` and `doctrine` (a vendor is written without its slash and must follow Composer's rule for a vendor name), and `package_types`, default `library`, `symfony-bundle` and the types of the official Symfony AI components (`symfony-ai-platform`, `symfony-ai-store`, `symfony-ai-message-store`, `symfony-ai-tool`, `symfony-ai-mate`). A list the owner sets replaces its default, and a list Intakt cannot accept stops it from starting.

## The command

`intakt:dependencies:decide <project> <head>` prints `new package <name>` for each new package, `owner <subject>: <reason>` for each finding, then `decision: routine` or `decision: needs the owner`, and exits with 0. Names and reasons come from the change's own files, so control characters are escaped: C0 and DEL with `addcslashes()` (a newline as `\n`), every other `\p{Cc}` (the C1 controls such as U+009B) as `\u{9b}`, after `mb_scrub()` replaced bytes that are no UTF-8. A change that cannot be read is one finding, `owner the change: the change could not be read: <reason>`: no mirror, a commit the mirror lacks, a shallow mirror, a manifest that is no regular file, a git call that fails, and one that cannot start or times out (`ChangedPaths` and `RevisionFiles` turn Symfony Process's exceptions into `ChangeNotRead`). A head that is not a full commit id, or whose length is not that of main's id in the mirror (a 40-character prefix in a SHA-256 mirror, `DecideDependencyChangeTest`), is refused with `CommitNameRefused`, and a project name that cannot be a folder name with `ProjectNameRefused`; both exit with 1, their message escaped like the findings.
