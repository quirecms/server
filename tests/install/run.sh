#!/bin/sh
# Installs published releases of Quire Server on this machine, as an owner would, and says what holds.
# For a throwaway Ubuntu 26.04 machine without Docker, as root:
#
#   run.sh update <from> <to>   <from> installed, a site added, updated to <to> by <from>'s own updater,
#                               undone, and updated again
#   run.sh fresh <version>      <version> installed on the clean machine, and a site added
#
# FROM_GATE and TO_GATE: the version of the Docker gate (YorvoGate) that <from> and the newest release run.
# LOGS: where the logs go (/root/install-test). .github/workflows/install-test.yaml runs it.
set -eu

mode=$1
# Said before anything is installed
: "${TO_GATE:?}"
[ "$mode" != update ] || : "${FROM_GATE:?}"
logs=${LOGS:-/root/install-test}
mkdir -p "$logs"
failures=0
probes=''

say() { printf '\n== %s\n' "$*"; }
ok() { printf '  ok    %s\n' "$*"; }
fail() { printf '  FAIL  %s\n' "$*"; failures=$((failures + 1)); }
check() { what=$1; shift; if "$@"; then ok "$what"; else fail "$what"; fi; }
site() { curl -sk --max-time 30 --resolve jane.test:443:127.0.0.1 "$@" https://jane.test/; }
# $1: a pattern; $2: a file that has something in it, but not that
lacks() { [ -s "$2" ] && ! grep -Eiq "$1" "$2"; }
env_of() { sed -n "s/^$2=//p" "$logs/$1.env" | head -n 1; }
stop() { [ -z "$probes" ] || kill "$probes" 2>/dev/null || true; }
trap stop EXIT

machine() {
	say 'The machine'
	uname -m
	sed -n 's/^PRETTY_NAME=//p' /etc/os-release
	echo "CPU: $(systemd-detect-virt 2>/dev/null || true), $(nproc) cores, $(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo) MB of memory"
	df -h / | tail -n 1
	check 'Docker is absent' sh -c '! command -v docker >/dev/null 2>&1 && [ ! -e /var/lib/docker ] && [ ! -e /etc/docker ]'
	check 'the machine runs AppArmor' grep -q '^Y' /sys/module/apparmor/parameters/enabled
	restriction
	check 'Quire Server'\''s AppArmor profile is not there yet' sh -c '! grep -q yorvogate-buildkit-rootless /sys/kernel/security/apparmor/profiles'
}

# The restriction the server's profile is for: builds passing without it would prove nothing
restriction() {
	echo "kernel.apparmor_restrict_unprivileged_userns = $(sysctl -n kernel.apparmor_restrict_unprivileged_userns 2>/dev/null || echo missing)"
	check 'user namespaces are restricted' sh -c '[ "$(sysctl -n kernel.apparmor_restrict_unprivileged_userns)" = 1 ]'
	check 'a user without a profile cannot mount in one' sh -c '! runuser -u nobody -- unshare -Ur sh -c "mount -t tmpfs none /mnt" 2>/dev/null'
}

# A release's installer, checked against its release.env (which the installer checks by its signature)
installer() {
	for file in release.env install.sh; do
		curl -fsSL --proto '=https' --retry 6 --retry-delay 10 -o "$logs/$1.$file" "https://github.com/quirecms/server/releases/download/v$1/$file"
	done
	mv "$logs/$1.release.env" "$logs/$1.env"
	check "$1's install.sh is the one its release names" sh -c "[ \"\$(sha256sum '$logs/$1.install.sh' | cut -d ' ' -f 1)\" = '$(env_of "$1" INSTALL_SH_SHA256)' ]"
}

install() {
	say "Installing $1"
	installer "$1"
	status=0
	sh "$logs/$1.install.sh" --email=tests@example.com --yes --test-certificates --no-os-updates >"$logs/install-$1.log" 2>&1 || status=$?
	sed 's/^/    /' "$logs/install-$1.log"
	check 'the installer ends well' [ "$status" = 0 ]
}

runs() {
	say "What runs, as $1"
	version=$(quire-server --version 2>&1 | head -n 1)
	echo "  $version"
	check "it says it is $1" [ "$version" = "Quire Server $1" ]
	check 'the agent runs the signed image' [ "$(docker inspect --format '{{.Config.Image}}' quire-server-agent-1)" = "$(env_of "$1" IMAGE)" ]
	check 'the agent runs on this processor' [ "$(docker exec quire-server-agent-1 uname -m)" = "$(uname -m)" ]
	docker ps --format '  {{.Names}} {{.Image}} {{.Status}}'
	gate=$(docker inspect --format '{{.Config.Image}}' quire-server-gate-1)
	check "the Docker gate is ${2}" sh -c "printf '%s' '$gate' | grep -qF 'yorvogate:${2}@sha256:'"
	# Both read first: a command that fails or says nothing must not pass for one with nothing to report
	status=0
	docker ps -a --filter name=quire-server- --format '{{.Names}} {{.Status}}' >"$logs/containers-$1.log" || status=$?
	check 'its containers are listed' [ "$status" = 0 ]
	check 'no container of the server is unhealthy or restarting' lacks 'unhealthy|restarting' "$logs/containers-$1.log"
	status=0
	quire-server status >"$logs/status-$1.log" 2>&1 || status=$?
	sed 's/^/    /' "$logs/status-$1.log"
	check 'its status is told' [ "$status" = 0 ]
	check 'with whether there are problems' grep -Eq 'No problems|problems? needs? you' "$logs/status-$1.log"
	check 'it runs its release'\''s files' lacks 'differ from its release|runs with other files' "$logs/status-$1.log"
}

monitoring() {
	say 'The Docker gate'\''s monitoring socket'
	socket=/run/quire-gate/admin/admin.sock
	stat -c '  %n: user %u, group %g, mode %a' "$socket" || true
	check 'only root and its group may connect (0:59990, 660)' [ "$(stat -c '%u:%g %a' "$socket" 2>/dev/null)" = '0:59990 660' ]
	check 'it answers ready' [ "$(curl -s -o /dev/null -w '%{http_code}' --unix-socket "$socket" http://gate/readyz)" = 200 ]
}

add_site() {
	say 'Adding a site'
	restriction
	check 'the server'\''s AppArmor profile is loaded' grep -q '^yorvogate-buildkit-rootless ' /sys/kernel/security/apparmor/profiles
	check 'and the server builds under it' [ "$(docker exec quire-server-agent-1 cat /run/quire-host/builder-apparmor)" = yorvogate-buildkit-rootless ]
	# The site's builder is there only while it builds
	: >"$logs/builders.log"
	(while :; do docker ps -q --filter name=quire-buildkit- | xargs -r docker inspect --format '{{.Name}} {{.HostConfig.SecurityOpt}}' >>"$logs/builders.log" 2>/dev/null; sleep 1; done) &
	watcher=$!
	status=0
	quire-server site:add jane --domain=jane.test --admin-email=jane@example.com --title=Jane >"$logs/add.log" 2>&1 || status=$?
	kill "$watcher" 2>/dev/null || true
	# Its password for the site's admin is in the log: shown only when there's no site
	[ "$status" = 0 ] || tail -n 60 "$logs/add.log" | sed 's/^/    /'
	check 'the site is built and added' [ "$status" = 0 ]
	sort -u "$logs/builders.log" | sed 's/^/  /'
	check 'its builder ran under the profile' grep -q 'apparmor=yorvogate-buildkit-rootless' "$logs/builders.log"
	quire-server site:list 2>/dev/null | sed 's/^/  /'
	served
	check 'the site runs on this processor' [ "$(docker exec jane-php-1 uname -m)" = "$(uname -m)" ]
}

served() { check 'the site is served, with its title' sh -c "curl -sk --max-time 30 --resolve jane.test:443:127.0.0.1 https://jane.test/ | grep -q Jane"; }

probing() {
	: >"$logs/probes-$1.log"
	(while :; do printf '%s %s\n' "$(date -u +%H:%M:%S)" "$(site -o /dev/null -w '%{http_code}' || true)" >>"$logs/probes-$1.log"; sleep 1; done) &
	probes=$!
}

probed() {
	sleep 5
	stop
	probes=''
	echo "  Answers during it, one request a second:"
	cut -d ' ' -f 2 "$logs/probes-$1.log" | sort | uniq -c | sed 's/^/  /'
	grep -v ' 200$' "$logs/probes-$1.log" | sed -n '1p;$p' | sed 's/^/    not 200: /'
}

# $1: a name for the logs; the rest: quire-server's arguments
move() {
	name=$1
	shift
	say "quire-server $*"
	probing "$name"
	status=0
	quire-server "$@" >"$logs/$name.log" 2>&1 || status=$?
	sed 's/^/    /' "$logs/$name.log"
	probed "$name"
	check 'it ends well' [ "$status" = 0 ]
}

machine
case "$mode" in
	update)
		from=$2
		to=$3
		install "$from"
		runs "$from" "${FROM_GATE:?}"
		add_site
		installer "$to"
		move update update --to="$to" --yes
		runs "$to" "${TO_GATE:?}"
		monitoring
		served
		move undo update --undo --yes
		runs "$from" "$FROM_GATE"
		served
		move update-again update --to="$to" --yes
		runs "$to" "$TO_GATE"
		monitoring
		served
		;;
	fresh)
		install "$2"
		runs "$2" "${TO_GATE:?}"
		monitoring
		add_site
		;;
	*) echo "update or fresh, not \"$mode\"" >&2; exit 2 ;;
esac

say 'Result'
echo "$failures check(s) failed on $(uname -m)."
[ "$failures" = 0 ]
