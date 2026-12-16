# shellcheck shell=sh
# The group the Docker gate's admin socket is for (QUIRE_SERVER_GATE_MONITOR_GID, 59990 unless set).
# Sourced by the "quire-server" command, which refuses to start the server with one that isn't a
# group's ID: the gate wouldn't start with it, and with it every operation on Docker.

# The ID, as server.env sets it (in the server's folder given), or the default. Only one pair of quotes
# around it is taken off, as Compose takes them off: anything else stays, and is refused below.
gate_monitor_gid() {
	gid=$(sed -n "s/^QUIRE_SERVER_GATE_MONITOR_GID=//p" "$1/server.env" 2>/dev/null | tail -n 1)
	case "$gid" in
		\"*\" | \'*\') [ "${#gid}" -lt 2 ] || gid=${gid#?} gid=${gid%?} ;;
	esac
	echo "${gid:-59990}"
}

# Why server.env's ID isn't one the gate can take, on one line; nothing when it is
gate_monitor_problem() {
	gid=$(gate_monitor_gid "$1")
	case "$gid" in
		*[!0-9]* | 0*) ;;
		*) if [ "${#gid}" -le 10 ] && [ "$gid" -le 4294967294 ]; then return 0; fi ;;
	esac
	echo "QUIRE_SERVER_GATE_MONITOR_GID in $1/server.env is \"$gid\": a group's ID from 1 to 4294967294 is needed (59990 if you leave it out). The Docker gate doesn't start without one."
}

# Who has the ID on this machine, when it isn't gate-monitor, on one line; nothing when it is (or the
# machine can't say): its members may read the gate's health and metrics
gate_monitor_warning() {
	command -v getent >/dev/null 2>&1 || return 0
	gid=$(gate_monitor_gid "$1")
	if ! entry=$(getent group "$gid" 2>/dev/null); then
		echo "No group here has the ID $gid (QUIRE_SERVER_GATE_MONITOR_GID): only root may read the Docker gate's health and metrics until one does (groupadd --gid $gid gate-monitor)."
		return 0
	fi
	[ "${entry%%:*}" = gate-monitor ] || echo "The group with ID $gid (QUIRE_SERVER_GATE_MONITOR_GID) is ${entry%%:*}, not gate-monitor: whoever is in it may read the Docker gate's health and metrics."
}
