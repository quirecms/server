#!/bin/sh
# Whether a release's image is an index of exactly the platforms it was built for, read from the
# registry's own answer (docker buildx imagetools inspect --raw) on standard input. Attestation manifests
# (SBOM, provenance) aside, its platforms must be <platforms> (comma-separated, e.g. linux/amd64; arm64's
# default variant v8 is left unsaid), each once. An update on a server whose processor isn't one of them
# must stop where it gets the image, before it changes anything: a server's docker pull refuses an index
# without its platform, but pulls a plain image for another platform, and the server is then touched
# before the agent fails to start.
#
#   docker buildx imagetools inspect --raw "$IMAGE@$DIGEST" | .github/release-platforms.sh <platforms>
set -eu

platforms=${1-}

refuse() {
	echo "::error::$1" >&2
	exit 1
}

raw=$(cat)
type=$(printf '%s' "$raw" | jq -r '.mediaType // empty' 2>/dev/null) || refuse "The registry's answer for the image isn't JSON."
case "$type" in
	application/vnd.oci.image.index.v1+json | application/vnd.docker.distribution.manifest.list.v2+json) ;;
	*) refuse "The image isn't an index of platforms (${type:-no media type}): a server on another processor would pull it and fail only after the update changed it." ;;
esac

# os/architecture[/variant] of every entry but attestations, sorted
found=$(printf '%s' "$raw" | jq -r '.manifests[] | select(.annotations["vnd.docker.reference.type"] != "attestation-manifest") | .platform | [.os, .architecture, (if .architecture == "arm64" and .variant == "v8" then empty else .variant // empty end)] | join("/")' | sort)
wanted=$(printf '%s\n' "$platforms" | tr ',' '\n' | sed '/^$/d' | sort)

[ -n "$wanted" ] || refuse 'No platforms given.'
[ -z "$(printf '%s\n' "$found" | uniq -d)" ] || refuse "The image names a platform twice: $(printf '%s\n' "$found" | uniq -d | tr '\n' ' ')"
[ "$found" = "$wanted" ] || refuse "The image is for $(printf '%s\n' "$found" | tr '\n' ' ')but the release is for $(printf '%s\n' "$wanted" | tr '\n' ' ')"

echo "The image is an index of $(printf '%s\n' "$found" | tr '\n' ' ')and its attestations."
