#!/bin/sh
# Whether a tag's own End to end run passed: waited for while it's running or not started yet, and the
# latest one for the tag counts (a re-run replaces a failed one). Only a run for this very tag counts:
# a final is tagged on its last candidate's commit, and the candidate's run tested the candidate's
# tag, not this one; nor do main's runs count (End to end skips a change to documentation only). The
# release workflow runs it before anything that can publish.
#
#   .github/release-end-to-end.sh <tag> <commit>
#
# Needs gh (signed in, actions: read) and jq; GITHUB_REPOSITORY names the repository. How long it waits:
# E2E_WAIT_ATTEMPTS checks (150), E2E_WAIT_SECONDS apart (30).
set -eu

tag=${1:?Usage: .github/release-end-to-end.sh <tag> <commit>}
commit=${2:?Usage: .github/release-end-to-end.sh <tag> <commit>}
repository=${GITHUB_REPOSITORY:?Set GITHUB_REPOSITORY}
attempts=${E2E_WAIT_ATTEMPTS:-150}
seconds=${E2E_WAIT_SECONDS:-30}

state=missing
run=null
attempt=0
while [ "$attempt" -lt "$attempts" ]; do
	attempt=$((attempt + 1))
	# Not piped: the default shell has no pipefail, and gh failing must stop it
	runs=$(gh api -X GET "repos/$repository/actions/workflows/e2e.yaml/runs" -f head_sha="$commit" -f event=push -F per_page=100)
	run=$(printf '%s' "$runs" | jq -c --arg tag "$tag" --arg commit "$commit" '[.workflow_runs[] | select(.head_branch == $tag and .head_sha == $commit)] | sort_by(.created_at) | last')
	state=$(printf '%s' "$run" | jq -r 'if . == null then "missing" elif .status != "completed" then "running" else (.conclusion // "running") end')
	[ "$state" = running ] || [ "$state" = missing ] || break
	if [ "$attempt" -lt "$attempts" ]; then sleep "$seconds"; fi
done

url=$(printf '%s' "$run" | jq -r '.html_url // "no run"')
if [ "$state" != success ]; then
	echo "::error::End to end on $tag: $state ($url). No release without it: re-run it, then this workflow." >&2
	exit 1
fi
echo "End to end on $tag passed: $url"
