#!/bin/sh
# Whether a release runs a released YorvoGate: the Dockerfile and compose.yaml in <directory> must each
# name one YorvoGate image (every reference outside comments, each once), the same in both, by digest,
# at a version without a pre-release part ("0.5.2", never "0.5.2-rc.1"). Candidates are held to it too: a final is its candidate's image with only its
# version changed, so a candidate that runs a pre-release would make a final that runs it.
#
#   .github/release-pins.sh <directory>
#
# Prints "yorvogate=<version>" for $GITHUB_OUTPUT.
set -eu

directory=${1:?Usage: .github/release-pins.sh <directory>}
image=ghcr.io/yorvolabs/yorvogate

refuse() {
	echo "::error::$1" >&2
	exit 1
}

# Every reference to the image in a file, comments left out, each once: a file must name exactly one
# YorvoGate, wherever and however often it names it
pinned() {
	grep -v '^[[:space:]]*#' "$2" | sed -n "s|.*$image:\([^[:space:]]*\).*|\1|p" | sort -u > "$work/found"
	case $(wc -l < "$work/found") in
	0) refuse "$1 names no YorvoGate image ($image)." ;;
	1) cat "$work/found" ;;
	*) refuse "$1 names more than one YorvoGate: $(tr '\n' ' ' < "$work/found")" ;;
	esac
}

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
# Not in $(…): a refusal there would end only the subshell
pinned "The Dockerfile" "$directory/Dockerfile" > "$work/dockerfile.pin"
pinned compose.yaml "$directory/compose.yaml" > "$work/compose.pin"
dockerfile=$(cat "$work/dockerfile.pin")
compose=$(cat "$work/compose.pin")
[ "$dockerfile" = "$compose" ] || refuse "The Dockerfile and compose.yaml run different YorvoGates: $dockerfile and $compose."

version=${dockerfile%%@*}
digest=${dockerfile#*@}
case $dockerfile in
*@sha256:*) ;;
*) refuse "YorvoGate $version isn't pinned by digest ($image:$version@sha256:…)." ;;
esac
echo "$digest" | grep -Eq '^sha256:[0-9a-f]{64}$' || refuse "YorvoGate $version's digest isn't a SHA-256: $digest."
echo "$version" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+$' || refuse "YorvoGate $version is a pre-release: a release runs a released YorvoGate."

echo "yorvogate=$version"
