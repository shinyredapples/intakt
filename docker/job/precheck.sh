#!/bin/sh
# The builder's own check, mounted read-only into the build job: it repeats the refusals of the hand-back that plain git can decide in the clone, so the builder fixes them in the same session.
# Usage: sh /input/precheck.sh, in the clone itself (not a linked worktree, where PR.md is looked up elsewhere); build.sh exports INTAKT_BUILD_BRANCH and INTAKT_BUILD_BASE (the branch's commit before the session) for it.
# Prints one line per refusal and exits with 1, or prints "precheck clean" and exits with 0; exits with 2 when it cannot check.
# Every line is fixed text, the reason the orchestrator would give (PrecheckScriptTest pins each to its case), and nothing read from the clone, because the output goes back to the model.
# Advice only: the orchestrator's hand-back check reads the bundle itself and decides, so nothing reads this script's result.
# With "size <target characters>" it measures the change instead (see review_size below), also before a commit or PR.md exists.
set -u

# The review size of everything the checkout holds against main, so the builder sees while it works whether its change stays within the size target.
# From the commit where the branch left main (INTAKT_BUILD_MAIN, main's commit before the session), so a rework counts its earlier builds and never a later main.
# Staged, unstaged and new files count, read through an index of its own, so the checkout's index and files stay as they are.
# Prose (.md and .txt files anywhere) counts the characters of its changed words, every other file the characters of its changed lines, as docs/design/05-architecture/07-reviews.md measures a head.
# Prints one line of fixed text and numbers and exits with 0 at or below the target, with 1 above it, and with 2 when it cannot measure.
review_size() {
    target="${1:-}"
    case "$target" in
        '' | *[!0-9]* | 0*) echo 'review size: the target is not a positive whole number of characters, so nothing was measured'; exit 2 ;;
    esac
    if [ -z "${INTAKT_BUILD_MAIN:-}" ]; then
        echo 'review size: main'"'"'s commit is not set, so nothing was measured'
        exit 2
    fi
    if ! top="$(git rev-parse --show-toplevel 2> /dev/null)" || ! cd "$top"; then
        echo 'review size: run it inside the checkout, so nothing was measured'
        exit 2
    fi
    export GIT_NO_REPLACE_OBJECTS=1
    if ! fork="$(git merge-base "$INTAKT_BUILD_MAIN" HEAD 2> /dev/null)"; then
        echo 'review size: the checkout shares no commit with main, so nothing was measured'
        exit 2
    fi
    if ! scratch="$(mktemp -d "${TMPDIR:-/tmp}/review-size.XXXXXX")"; then
        echo 'review size: no scratch folder could be made, so nothing was measured'
        exit 2
    fi
    trap 'rm -rf "$scratch"' EXIT
    # The word pattern is given, because a diff driver of the checkout's attributes could set another one.
    if ! GIT_INDEX_FILE="$scratch/index" git read-tree HEAD > /dev/null 2>&1 \
        || ! GIT_INDEX_FILE="$scratch/index" git add --all -- . > /dev/null 2>&1 \
        || ! GIT_INDEX_FILE="$scratch/index" git diff --cached --no-color --no-ext-diff --no-textconv --no-renames --no-relative --unified=0 "$fork" -- . ':(exclude)*.md' ':(exclude)*.txt' > "$scratch/code" 2> /dev/null \
        || ! GIT_INDEX_FILE="$scratch/index" git diff --cached --no-color --no-ext-diff --no-textconv --no-renames --no-relative --unified=0 --word-diff=porcelain --word-diff-regex='[^[:space:]]+' "$fork" -- '*.md' '*.txt' > "$scratch/prose" 2> /dev/null \
        || ! code="$(changed_characters "$scratch/code")" \
        || ! prose="$(changed_characters "$scratch/prose")"; then
        echo 'review size: git could not read the change, so nothing was measured'
        exit 2
    fi
    total=$((code + prose))
    if [ "$total" -gt "$target" ]; then
        echo "review size: $total characters against main (code $code, prose $prose), above the target of $target"
        exit 1
    fi
    echo "review size: $total characters against main (code $code, prose $prose), at or below the target of $target"
    exit 0
}

# The characters of the changed lines of each hunk (the words, in a word diff), without their +/- marks and line ends; the file headers before a hunk are no change.
changed_characters() {
    # Into a file first, so a failed awk fails the measure instead of counting nothing.
    awk '/^diff --git /{ hunk = 0; next } /^@@/{ hunk = 1; next } hunk && /^[-+]/{ print substr($0, 2) }' "$1" > "$1.changed" || return 1
    # Counted in a UTF-8 locale, so a character of several bytes counts once.
    count="$(tr -d '\n' < "$1.changed" | LC_ALL=C.UTF-8 wc -m)" || return 1
    count="$(printf '%s' "$count" | tr -d ' ')"
    case "$count" in
        '' | *[!0-9]*) return 1 ;;
    esac
    printf '%s\n' "$count"
}

if [ "${1:-}" = size ]; then
    review_size "${2:-}"
fi

branch="${INTAKT_BUILD_BRANCH:-}"
base="${INTAKT_BUILD_BASE:-}"
if [ -z "$branch" ] || [ -z "$base" ]; then
    echo 'precheck: the session'"'"'s branch and starting commit are not set, so nothing was checked'
    exit 2
fi

if ! top="$(git rev-parse --show-toplevel 2> /dev/null)" || ! cd "$top"; then
    echo 'precheck: run it inside the checkout, so nothing was checked'
    exit 2
fi

# A replace ref of the clone would make git read another object's content under an ID; the bundle packs the objects themselves, so the check reads them too.
export GIT_NO_REPLACE_OBJECTS=1

refused=0
refuse() {
    printf '%s\n' "$1"
    refused=1
}

# --literally, because only the ID is compared here: a format git would not write is the hand-back's to judge.
ids_match() {
    printf '%s\n' "$1" | while read -r id; do
        type="$(git cat-file -t "$id" 2> /dev/null < /dev/null)" || exit 1
        actual="$(git cat-file "$type" "$id" 2> /dev/null < /dev/null | git hash-object --literally -t "$type" --stdin 2> /dev/null)" || exit 1
        [ "$actual" = "$id" ] || exit 1
    done
}

# The branch by its full name, because only refs/heads/<branch> is bundled, whatever the checkout is on.
# The ref is read without peeling it to its commit, which would read the object and fail on a damaged one as it does on a missing branch.
if ! head="$(git rev-parse --verify --quiet "refs/heads/$branch" 2> /dev/null)" || [ "$head" = "$base" ]; then
    refuse 'the build made no commit on the task'"'"'s branch'
# The head itself first, because every check below reads it and would fail on a damaged one with another line.
elif [ "$(git cat-file -t "$head" 2> /dev/null)" != commit ] || ! ids_match "$head"; then
    refuse 'the bundle holds a commit git would not write'
else
    fast_forward=1
    # Stricter than the hand-back on a first build, which accepts any start on main, because the builder is told to build on the branch as it received it.
    if ! git merge-base --is-ancestor "$base" "$head" 2> /dev/null \
        || [ -n "$(git rev-list --max-parents=0 --max-count=1 "$head" --not "$base" 2> /dev/null)" ]; then
        refuse 'the bundle is not a fast-forward of the pushed branch, or does not start on main before the first push'
        fast_forward=0
    fi
    # No build is asked to merge main yet, so every new merge commit is refused.
    if [ -n "$(git rev-list --min-parents=2 --max-count=1 "$head" --not "$base" 2> /dev/null)" ]; then
        refuse 'the bundle holds a merge commit, and no merge of main was asked'
    fi
    # Only a fast-forward has new objects to walk; a branch behind the start has none, and its one line already says what to fix.
    if [ "$fast_forward" -eq 1 ]; then
        # Git refuses to bundle a commit whose objects it cannot traverse, so walk them as the bundle does.
        # The pack is written to nowhere: packing reads every blob, so a corrupt one fails here as it would in the bundle.
        # Neither reading nor packing compares an object with its ID, so each new object is hashed again: one stored under another object's ID is left out of what the commit needs.
        if ! objects="$(git rev-list --objects --no-object-names "$head" --not "$base" 2> /dev/null)"; then
            refuse 'the bundle holds a commit git would not write'
        elif [ -n "$objects" ] && { ! printf '%s\n' "$objects" | git pack-objects --stdout > /dev/null 2>&1 || ! ids_match "$objects"; }; then
            refuse 'the bundle holds a commit git would not write'
        fi
    fi
fi

# A link is not handed back, because build.sh copies PR.md only when it is a regular file.
if [ ! -f PR.md ] || [ -L PR.md ]; then
    refuse 'the build wrote no pull request text to PR.md'
fi

if [ "$refused" -ne 0 ]; then
    exit 1
fi
echo 'precheck clean'
