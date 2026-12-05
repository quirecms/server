# shellcheck shell=sh
# Whether the server runs its release's files, as "quire-server status" shows it. Sourced by the
# "quire-server" command, on the host: the agent doesn't see the server's folder.
#
# A running container keeps the files it started with; Compose makes it again when its configuration
# changes, and the label org.quirecms.server.files (the checksums of the release's files it mounts)
# is what changes it. What goes unseen otherwise: a release's file edited by hand (its label stays),
# a container that runs with another label than the server's files give it, and one that reads
# other bytes than the host's file it mounts. A file mounts by its inode: one edited in place is
# what the container reads too, but one written anew (as an update writes the release's files, or
# an editor that replaces the file) leaves the container on the old one, whatever its label.

# One line each, for the agent to say: "changed <path>" for a release's file that isn't as the
# install or the last update left it (from their record of its checksums; none: not checked), and
# "stale <service>" for a container whose label isn't the one in the server's compose.yaml, or that
# reads a file of the server's folder other than the host has it.
release_drift() {
	folder=$1
	# Where each process's view of its files is (/proc; another folder only for the tests)
	proc=${2:-/proc}
	if [ -f "$folder/.installed-files" ]; then
		# Each file's line "./path: OK", or "FAILED" (GNU adds " open or read" for one that's gone);
		# without --quiet, which BusyBox's lacks. A file's name is only ever text here.
		(cd "$folder" && LC_ALL=C sha256sum -c .installed-files 2>/dev/null) | sed -n 's#^\./##; s#: FAILED.*$##p' | head -n 20 | sed 's/^/changed /'
	fi
	real=$(cd "$folder" 2>/dev/null && pwd -P)
	for service in front gate database; do
		expected=$(awk -v service="$service" '
			/^[^ #]/ { in_services = ($0 ~ /^services:/) ; current = ""; next }
			in_services && /^  [a-z][a-z-]*:[ \t]*$/ { current = $1; sub(/:$/, "", current); next }
			current == service && /^[ \t]+org\.quirecms\.server\.files:/ { value = $0; sub(/^[^:]*:[ \t]*/, "", value); gsub(/"/, "", value); print value; exit }
		' "$folder/compose.yaml" 2>/dev/null)
		[ -n "$expected" ] || continue
		# A container that isn't there is said elsewhere (its service isn't running)
		running=$(docker inspect --format '{{index .Config.Labels "org.quirecms.server.files"}}' "quire-server-$service-1" 2>/dev/null) || continue
		if [ "$running" != "$expected" ]; then
			echo "stale $service"
			continue
		fi
		# The bytes it reads of each file of the server's folder it mounts, against the host's: read on
		# the host (run as root) through the container's own view of its files, so it needs no tool in
		# its image (the gate's has none) and the container doesn't answer for itself. Only compared,
		# never shown; given at most 10 seconds each. A container whose view can't be read isn't said
		# to be stale.
		pid=$(docker inspect --format '{{.State.Pid}}' "quire-server-$service-1" 2>/dev/null) || continue
		case $pid in '' | 0 | *[!0-9]*) continue ;; esac
		docker inspect --format '{{range .Mounts}}{{if eq .Type "bind"}}{{.Source}}{{"\t"}}{{.Destination}}{{"\n"}}{{end}}{{end}}' "quire-server-$service-1" 2>/dev/null |
			while IFS='	' read -r source destination; do
				case $source in "$folder"/* | "$real"/*) ;; *) continue ;; esac
				[ -f "$source" ] || continue
				host=$(sha256sum < "$source") || continue
				# (opened by sha256sum, within its time: not by this shell, which nothing would stop)
				inside=$(timeout 10 sha256sum "$proc/$pid/root$destination" 2>/dev/null) || continue
				if [ "${host%% *}" != "${inside%% *}" ]; then
					echo "stale $service"
					break
				fi
			done
	done
}
