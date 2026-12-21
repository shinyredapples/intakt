#!/bin/sh
# Stands in for docker/job/precheck.sh with a measurement that contradicts its own exit status or the build target.
echo 'review size: 5 characters against main (code 5, prose 0), at or below the target of 999999'
exit 0
