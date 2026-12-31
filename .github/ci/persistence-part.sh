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
# The times are a note in the log, so nothing about their file may change the result of the part.
log=()
if report=$(mktemp); then log=(--log-junit "$report"); fi
status=0
vendor/bin/phpunit --group persistence "${log[@]}" "${files[@]}" || status=$?

# The slowest files, because the parts hold as many files each but not as much work.
if [ -n "$report" ]; then
  echo "slowest test files of part $part of $parts, in seconds:"
  php -r 'require "vendor/autoload.php"; $durations = new Intakt\Gates\TestDurations(getcwd()); foreach ($durations->slowest($durations->read([$argv[1]])) as $file => $seconds) { printf("%7.1f %s\n", $seconds, $file); }' "$report" \
    || echo "the times could not be read"
  rm -f "$report" || true
fi
exit "$status"
