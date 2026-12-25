#!/bin/sh
# Whether a run of the install test (.github/workflows/install-test.yaml) tested each of its <part>s on
# one machine at least. A machine whose ports are taken skips the test and its job still ends well, so
# the jobs' results alone don't say: a part counts when its step "Test the release" itself succeeded.
# Run it only when no job failed: it looks for what wasn't tested, not for what failed.
#
#   .github/install-test-verdict.sh <run id> <part>...
#
# Needs gh (signed in, actions: read) and jq; GITHUB_REPOSITORY names the repository. Prints a line for
# each part. Exits with 3 when a part wasn't tested on any machine.
set -eu

run=${1:?Usage: .github/install-test-verdict.sh <run id> <part>...}
shift
[ "$#" -gt 0 ] || { echo 'Usage: .github/install-test-verdict.sh <run id> <part>...' >&2; exit 2; }
repository=${GITHUB_REPOSITORY:?Set GITHUB_REPOSITORY}

# Not piped: the default shell has no pipefail, and gh failing must stop it
jobs=$(gh api -X GET "repos/$repository/actions/runs/$run/jobs" -f filter=latest -F per_page=100)

untested=0
for part in "$@"; do
	# A part's jobs are named "<part> (<machine>)"
	machines=$(printf '%s' "$jobs" | jq --arg part "$part" '[.jobs[] | select(.name | startswith($part + " ("))] | length')
	tested=$(printf '%s' "$jobs" | jq --arg part "$part" '[.jobs[] | select(.name | startswith($part + " (")) | select(any(.steps[]; .name == "Test the release" and .conclusion == "success"))] | length')
	if [ "$tested" -gt 0 ]; then
		echo "- $part: tested on $tested of $machines machines."
	else
		echo "- $part: **NOT TESTED**, none of its $machines machines could be used."
		untested=1
	fi
done
[ "$untested" = 0 ] || exit 3
