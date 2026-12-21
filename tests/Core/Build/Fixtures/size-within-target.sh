#!/bin/sh
# Stands in for docker/job/precheck.sh where a test's accepted head is no commit of a repository, so its build goes on past the size measure of the hand-back check.
echo 'review size: 1 characters against main (code 1, prose 0), at or below the target of 120000'
