#!/usr/bin/env bash
# Runs one part of the persistence group, given as <part>/<parts>. The parts come from PHPUnit's own list of the group's
# test files, dealt out in turn, so each file is in exactly one part and a new test needs no entry anywhere.
set -euo pipefail

if [[ ! ${1:-} =~ ^([1-9])/([1-9])$ ]] || (( BASH_REMATCH[1] > BASH_REMATCH[2] )); then
  echo "::error::no such part of the persistence group: ${1:-none given}"
  exit 2
fi
part=${BASH_REMATCH[1]}
parts=${BASH_REMATCH[2]}

# In a variable first, because a failure inside a process substitution would go unnoticed; -u, because a file listed
# twice could land in two parts.
listing=$(vendor/bin/phpunit --group persistence --list-test-files)
listing=$(LC_ALL=C sort -u <<< "$listing")
all=0
files=()
while IFS= read -r line; do
  [[ $line == ' - '* ]] || continue
  if (( all % parts == part - 1 )); then files+=("${line#' - '}"); fi
  all=$((all + 1))
done <<< "$listing"

if [ "${#files[@]}" -eq 0 ]; then
  echo "::error::part $part of $parts of the persistence group holds no test file ($all listed)"
  exit 1
fi
echo "part $part of $parts: ${#files[@]} of $all test files"
exec vendor/bin/phpunit --group persistence "${files[@]}"
