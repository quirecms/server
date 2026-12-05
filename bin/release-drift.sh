# shellcheck shell=sh
# Whether the server runs its release's files, as "quire-server status" shows it. Sourced by the
# "quire-server" command, on the host: the agent doesn't see the server's folder.
#
# A running container keeps the files it started with; Compose makes it again when its configuration
# changes, and the label org.quirecms.server.files (the checksums of the release's files it mounts)
# is what changes it. Two things go unseen otherwise: a release's file edited by hand (its label
# stays, so nothing is made again and the container keeps the old file), and a container that runs
# with another label than the server's files give it.

# One line each, for the agent to say: "changed <path>" for a release's file that isn't as the
# install or the last update left it (from their record of its checksums; none: not checked), and
# "stale <service>" for a container whose label isn't the one in the server's compose.yaml.
release_drift() {
	folder=$1
	if [ -f "$folder/.installed-files" ]; then
		# Each file's line "./path: OK", or "FAILED" (GNU adds " open or read" for one that's gone);
		# without --quiet, which BusyBox's lacks. A file's name is only ever text here.
		(cd "$folder" && LC_ALL=C sha256sum -c .installed-files 2>/dev/null) | sed -n 's#^\./##; s#: FAILED.*$##p' | head -n 20 | sed 's/^/changed /'
	fi
	for service in front gate database; do
		expected=$(awk -v service="$service" '
			/^[^ #]/ { in_services = ($0 ~ /^services:/) ; current = ""; next }
			in_services && /^  [a-z][a-z-]*:[ \t]*$/ { current = $1; sub(/:$/, "", current); next }
			current == service && /^[ \t]+org\.quirecms\.server\.files:/ { value = $0; sub(/^[^:]*:[ \t]*/, "", value); gsub(/"/, "", value); print value; exit }
		' "$folder/compose.yaml" 2>/dev/null)
		[ -n "$expected" ] || continue
		# A container that isn't there is said elsewhere (its service isn't running)
		running=$(docker inspect --format '{{index .Config.Labels "org.quirecms.server.files"}}' "quire-server-$service-1" 2>/dev/null) || continue
		[ "$running" = "$expected" ] || echo "stale $service"
	done
}
