#!/bin/sh
# Which releases the install test (.github/workflows/install-test.yaml) installs: the release of <tag>,
# or the latest one when there's none, and the one before it, which updates to it. The one before is the
# highest version below it that isn't a release candidate: a candidate is updated to from the last final.
#
#   .github/install-test-releases.sh [<tag>]
#
# Needs gh (signed in) and jq; GITHUB_REPOSITORY names the repository. Prints "from=<version>" and
# "to=<version>" for $GITHUB_OUTPUT.
set -eu

tag=${1-}
repository=${GITHUB_REPOSITORY:?Set GITHUB_REPOSITORY}

refuse() {
	echo "::error::$1" >&2
	exit 1
}

# Not piped: the default shell has no pipefail, and gh failing must stop it
releases=$(gh api -X GET "repos/$repository/releases" -F per_page=100)

# A version's numbers, compared as numbers (0.10.0 is after 0.9.0); null for any other tag
version='def version: if test("\\Av[0-9]+\\.[0-9]+\\.[0-9]+(-rc\\.[0-9]+)?\\z") then ltrimstr("v") | split("-")[0] | split(".") | map(tonumber) else null end;'
final='def finals: [.[] | select((.draft or .prerelease) | not) | .tag_name | select(contains("-") | not) | select(version != null)];'

if [ -z "$tag" ]; then
	tag=$(printf '%s' "$releases" | jq -r "$version $final finals | max_by(version) // empty")
	[ -n "$tag" ] || refuse 'There is no release to test.'
fi
known=$(printf '%s' "$releases" | jq -r --arg tag "$tag" "$version"'[.[] | select(.draft | not) | .tag_name | select(. == $tag and version != null)] | length')
[ "$known" = 1 ] || refuse 'The tag given is not a published release.'

from=$(printf '%s' "$releases" | jq -r --arg tag "$tag" "$version $final"'finals | map(select(version < ($tag | version))) | max_by(version) // empty')
[ -n "$from" ] || refuse "There is no release before $tag to update from."

echo "from=${from#v}"
echo "to=${tag#v}"
