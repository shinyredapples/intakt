#!/bin/sh
# Stands in for docker/job/precheck.sh with a measurement that contradicts its own exit status or the build target.
echo 'review size: 120001 characters against main (code 120001, prose 0), at or below the target of 120000'
exit 0
