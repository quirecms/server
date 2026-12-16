#!/bin/sh
# Who may read the Docker gate's admin socket (its health and metrics): said in the server's log at
# each start, by the "host-setup" service (compose.yaml), in the host's root ("chroot /host"), so it
# names the host's own group and users. The socket is root's and its group's (0660); the group is the
# one whose ID server.env's QUIRE_SERVER_GATE_MONITOR_GID gives (59990 unless set).
#
# Writes only to its standard error, and changes nothing on the machine: making the group and giving
# it its members is the machine's owner's. Exits 1 only for an ID that isn't one.
set -eu

socket=/run/quire-gate/admin/admin.sock
gid=${QUIRE_SERVER_GATE_MONITOR_GID:-59990}

case "$gid" in
	'' | *[!0-9]* | 0?*)
		echo "QUIRE_SERVER_GATE_MONITOR_GID in server.env isn't a group's ID (a number from 1 to 4294967294): the gate's admin socket ($socket) has no group." >&2
		exit 1
		;;
esac
if [ "${#gid}" -gt 10 ] || [ "$gid" -lt 1 ] || [ "$gid" -gt 4294967294 ]; then
	echo "QUIRE_SERVER_GATE_MONITOR_GID in server.env isn't a group's ID (a number from 1 to 4294967294): the gate's admin socket ($socket) has no group." >&2
	exit 1
fi

if ! entry=$(getent group "$gid"); then
	echo "The gate's admin socket ($socket: health and metrics) is for the group with ID $gid, which this machine doesn't have: only root may read it. To let a monitoring user read it: groupadd --gid $gid gate-monitor && usermod --append --groups gate-monitor <user>." >&2
	exit 0
fi

name=${entry%%:*}
members=${entry##*:}
# Users whose own group it is are in it too, without being listed
own=$(getent passwd | awk -F: -v gid="$gid" '$4 == gid { printf "%s%s", sep, $1; sep = "," }')
everyone=$(printf '%s\n%s\n' "$members" "$own" | tr ',' '\n' | sed '/^$/d' | sort -u | paste -sd, - | sed 's/,/, /g')

echo "The gate's admin socket ($socket: health and metrics) is for the group $name (ID $gid): ${everyone:-no user is in it}." >&2
if [ "$name" != gate-monitor ]; then
	echo "The group with ID $gid is $name, not gate-monitor: whoever is in it may read the gate's health and metrics. If that isn't what you meant, set QUIRE_SERVER_GATE_MONITOR_GID in server.env to a free ID, then \"quire-server up\"." >&2
fi
