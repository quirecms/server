#!/bin/sh
# Quire Server end to end, in a throwaway Docker-in-Docker container: a site installed by hand, then
# the server installed with install.sh (which adopts it), a real site from Packagist added and
# removed with quire-server, the front door's routing and refusals, the sites' isolation. Nothing touches the machine's own Docker but that one container.
#
#   tests/e2e/run.sh [agent-image]
#   KEEP=1 tests/e2e/run.sh …          keeps the machine and the sites afterwards, to look around
#   E2E_ONLY=git tests/e2e/run.sh …    the server and one part only: adopt, sites or git
#   E2E_ONLY=release tests/e2e/run.sh  this checkout's install.sh installs the latest published release
#                                             (its signatures checked) and adds a site with its agent
#   E2E_ONLY=update tests/e2e/run.sh … the server, installed from this checkout, updates itself to the
#                                             published release (E2E_UPDATE_TO, else 0.4.0: the first with a Docker gate)
#   E2E_ONLY=backups tests/e2e/run.sh … backups off the server (restic, on an S3 service of its own)
#   E2E_ONLY=database tests/e2e/run.sh … the server's PostgreSQL upgraded to the next major
#                                             (E2E_POSTGRES_NEXT, else 19-alpine), undone, cleaned
#   E2E_ONLY=links tests/e2e/run.sh …  sites' links: the last release before them (0.3.1) installed with
#                                             a site on the shared networks, moved to this checkout (its files and agent),
#                                             a second site added; what each reaches of the other and the server
#   E2E_ONLY=rollback tests/e2e/run.sh … a release before 0.6 (E2E_ROLLBACK_FROM, else 0.5.2) refused by this
#                                             release's first step, then updated with its own updater to a
#                                             published 0.6 (E2E_ROLLBACK_TO, else 0.6.1), moved to this checkout
#                                             and rolled back (its files put back as the updater does); then
#                                             updated with that release's own updater to a published 0.7
#                                             (E2E_ROLLBACK_NEXT, else 0.7.3: YorvoGate 0.4.0), moved to this
#                                             checkout and rolled back again; then the same with the
#                                             published 0.10 (E2E_ROLLBACK_LATEST, else 0.10.1: YorvoGate 0.5.4),
#                                             whose gate keeps its state both ways: every site served after
#                                             each step
#   E2E_CACHE=1 tests/e2e/run.sh …     keeps the machine's images and build cache between runs
#                                             (in the volume quire-server-e2e-cache; one run at a time)
#
# With an agent image (e.g. one built with "docker build -t quire-server-agent:test ."), it's
# loaded instead of built inside. Needs privileged containers (Docker-in-Docker).
set -eu

here=$(cd "$(dirname "$0")/../.." && pwd)
dind=quire-server-e2e-$$
image=${1:-}
failures=0

# What a log says, whatever lines the console's box broke it over
said() { tr -s ' \n' '  ' <"$1" | grep -q "$2"; }
pass() { printf '  \033[32mok\033[0m   %s\n' "$1"; }
fail() { printf '  \033[31mFAIL\033[0m %s\n' "$1"; failures=$((failures + 1)); }
check() {
	if output=$(eval "$2" 2>&1); then pass "$1"; else fail "$1"; explain "$2" "$output"; fi
}
# Why a check failed, in the run's own output (CI's log is all there is afterwards): what it said, and
# the end of each of this run's logs it reads. Only the run's own throwaway secrets can be in them.
explain() {
	if [ -n "$2" ]; then
		echo '         what it said (its last 20 lines):'
		printf '%s\n' "$2" | tail -n 20 | sed 's/^/         | /'
	fi
	for file in $(printf '%s\n' "$1" | grep -oE "$logs/[A-Za-z0-9._-]+" | sort -u); do
		[ -f "$file" ] || continue
		echo "         ${file#"$logs"/} (its last 40 lines):"
		tail -n 40 "$file" | sed 's/^/         | /'
	done
}
inside() { docker exec "$dind" sh -c "$1"; }
# What the server's updater runs (update, backups:setup, database:upgrade) is read to its end: "grep -c", not
# "grep -q", which stops at the first match. That ends the command but not its container, and the next one is
# refused while it runs.
# The front door reads the host's files: each file of the server's folder it mounts (a folder mount, as
# 0.4.0's pages, isn't compared), in the container and on the host, byte for byte; at least one
front_files_match() { inside 'n=0; for m in $(docker inspect -f "{{range .Mounts}}{{if eq .Type \"bind\"}}{{.Source}}|{{.Destination}} {{end}}{{end}}" quire-server-front-1); do s=${m%%|*}; d=${m#*|}; case $s in /srv/quire/server/*) ;; *) continue ;; esac; [ -f "$s" ] || continue; [ "$(sha256sum < "$s" | cut -d " " -f 1)" = "$(docker exec quire-server-front-1 sha256sum "$d" | cut -d " " -f 1)" ] || exit 1; n=$((n + 1)); done; [ "$n" -gt 0 ]'; }
# The front door reads the hand edit of its Caddyfile, as the host has it: its last line, and the host's, said either way
# (with the file each reads), so a failure shows which side differs
front_reads_edit() {
	seen=$(inside 'docker exec quire-server-front-1 tail -n 1 /etc/caddy/Caddyfile' 2>&1)
	echo "the front door's last line: $seen"
	inside 'p=$(docker inspect -f "{{.State.Pid}}" quire-server-front-1); echo "the host'\''s: $(tail -n 1 /srv/quire/server/front/Caddyfile), inode $(stat -c %i /srv/quire/server/front/Caddyfile); the front door'\''s: inode $(stat -L -c %i /proc/$p/root/etc/caddy/Caddyfile), mounted from $(docker inspect -f "{{range .Mounts}}{{.Source}} {{end}}" quire-server-front-1)"' 2>&1
	[ "$seen" = '# edited by hand' ] && front_files_match
}
# The gate's settings, as the gate reads them: its image has no tool to ask it with, so read through
# its own view of its files (/proc/<its process>/root), as root on the machine
gate_files_match() { inside 'p=$(docker inspect -f "{{.State.Pid}}" quire-server-gate-1) && [ "$p" -gt 0 ] && [ "$(sha256sum < /srv/quire/server/gate/yorvogate.yaml | cut -d " " -f 1)" = "$(sha256sum < /proc/$p/root/etc/yorvogate/yorvogate.yaml | cut -d " " -f 1)" ]'; }
# "quire-server status" finds the server running its release's files (bin/release-drift.sh)
no_drift() { ! inside 'quire-server status 2>&1' | grep -Eq "differ from its release|runs with other files"; }
# A container's stops since a time (Unix seconds): "<nanoseconds> kill|die <exit code>", one a line
worker_stops() { inside "docker events --since $2 --until \$(date +%s) --filter container=$1 --filter event=kill --filter event=die --format '{{.TimeNano}} {{.Action}} {{index .Actor.Attributes \"exitCode\"}}'"; }
# Each stop ended by itself (its job finished, PHP's pcntl), not by Docker's kill after its grace period:
# exit 0, within 5 s of the stop signal; and there was one. (A worker may also exit 0 unasked, e.g. at
# its time limit.)
# The site's containers starting and dying since a time: "<nanoseconds> <name> start|die", one a line
site_events() { inside "docker events --since $2 --until \$(date +%s) --filter type=container --filter label=com.docker.compose.project=$1 --filter event=start --filter event=die --format '{{.TimeNano}} {{.Actor.Attributes.name}} {{.Action}}'"; }
# SQL in the database of the e2e's site jane, as its own role (as the site makes its tables)
site_sql() { inside "docker exec -e PGPASSWORD=$postgres_password quire-server-database-1 psql -U postgres -d site_jane -qAtc \"SET ROLE site_jane; $1\""; }
# A restore ran in the site's one-off container ("<site>-php-oneoff") while neither its web container
# nor its worker ran: both stopped before it started, and neither started before it ended
restored_offline() { awk -v php="$2-php-1" -v worker="$2-worker-1" -v oneoff="$2-php-oneoff" 'BEGIN { up[php] = 1; up[worker] = 1 } ($2 == php || $2 == worker) { up[$2] = ($3 == "start"); if (during && $3 == "start") bad = 1 } $2 == oneoff { if ($3 == "start") { runs++; during = 1; if (up[php] || up[worker]) bad = 1 } else during = 0 } END { exit !(runs > 0 && !bad) }' "$1"; }
# What the front door answers for the site, every 0.3 s, into /root/probes.log, until stop_probing. It
# holds a request up to 10 s while the site is down (lb_try_duration), then says it's unavailable (503).
probe() { inside "nohup sh -c 'while :; do curl -sk $resolve -o /dev/null -w \"%{http_code}\\n\" --max-time 30 https://jane.test/; sleep 0.3; done' > /root/probes.log 2>&1 & echo \$! > /root/probes.pid"; }
stop_probing() { inside 'kill $(cat /root/probes.pid) 2>/dev/null; sort /root/probes.log | uniq -c'; }
stopped_by_itself() { awk '$2 == "kill" && !sent { sent = $1 } $2 == "die" { dies++; if ($3 != 0 || (sent && $1 - sent > 5e9)) bad = 1; sent = 0 } END { exit !(dies > 0 && !bad) }' "$1"; }
# The names of the image a container runs. Its Config.Image is no name since YorvoGate 0.3: the gate
# names the checked image to Docker by its ID ("<repository>@<ID>", or the ID on the classic store).
image_names() { inside "docker image inspect --format '{{join .RepoTags \" \"}}' \$(docker inspect --format '{{.Image}}' $1)"; }
# A site's files from quire/skeleton, with Composer in the machine (its folder $1, mounted from $2): tried
# once more 30 s later, as the server itself does, when GitHub fails for a moment (HTTP 504s, 2026-11-07)
skeleton() {
	create="docker run --rm -v $2:$2 composer:2.10.3 create-project quire/skeleton $1 '^0.1' --no-install --no-scripts --no-plugins --no-interaction --no-progress -q"
	inside "$create" || { echo '    (getting the skeleton failed: once more in 30 s)'; sleep 30; inside "rm -rf $1 && $create"; }
}

# This run's logs (runs may go side by side: E2E_ONLY). With E2E_EVIDENCE (CI keeps it when a run
# fails), written there as they're made: a run ended from outside (a hung part's timeout) keeps them too.
if [ -n "${E2E_EVIDENCE:-}" ]; then
	logs=$E2E_EVIDENCE/logs
	mkdir -p "$logs"
else
	logs=$(mktemp -d)
fi

# A failed run's evidence first (tests/e2e/evidence.sh), uninterrupted: a run ended by a signal comes
# here too, and CI's second signal follows within seconds
cleanup() {
	status=$?
	trap '' INT TERM
	if [ "$status" -ne 0 ] && [ -n "${E2E_EVIDENCE:-}" ]; then sh "$here/tests/e2e/evidence.sh" "$dind" "$E2E_EVIDENCE"; fi
	if [ "${KEEP:-}" = 1 ]; then echo "Kept: docker exec -it $dind sh  (remove it with: docker rm -f -v $dind)"; return; fi
	docker rm -f -v "$dind" >/dev/null 2>&1 || true
	if [ -z "${E2E_EVIDENCE:-}" ]; then rm -rf "$logs"; fi
}
trap cleanup EXIT
trap 'exit 1' INT TERM

echo '== A machine of its own (Docker-in-Docker)'
# Whether a part runs (all of them unless E2E_ONLY names one; the release and the update only when named)
want() { [ -z "${E2E_ONLY:-}" ] || [ "$E2E_ONLY" = "$1" ]; }
release() { [ "${E2E_ONLY:-}" = release ]; }
updating() { [ "${E2E_ONLY:-}" = update ]; }
backingup() { [ "${E2E_ONLY:-}" = backups ]; }
upgrading() { [ "${E2E_ONLY:-}" = database ]; }
linking() { [ "${E2E_ONLY:-}" = links ]; }
rollingback() { [ "${E2E_ONLY:-}" = rollback ]; }
# Installed from a published release (its signatures checked: the latest, or for links 0.3.1), not from this checkout
from_release() { release || linking || rollingback; }
cache=''
if [ "${E2E_CACHE:-}" = 1 ]; then cache='-v quire-server-e2e-cache:/var/lib/docker'; fi
# Docker Hub refuses anonymous pulls now and then (CI's runners are anonymous): the machine's image, and
# what Docker pulls inside it from Docker Hub, come through Google's mirror of it (Docker falls back to
# Docker Hub itself). Pinned by digest: the same image from either.
# On a host whose AppArmor restricts user namespaces (Ubuntu 23.10 and later), the machine runs under the
# profile gate/host-setup.sh loads (E2E_DIND_APPARMOR, its output): its own Docker has no AppArmor, so
# sites' rootless builders inside it get their user namespace from it.
apparmor=''
case "${E2E_DIND_APPARMOR:-none}" in none | '') ;; *) apparmor="--security-opt apparmor=$E2E_DIND_APPARMOR" ;; esac
# shellcheck disable=SC2086 # $cache and $apparmor are empty or two words
docker run -d --privileged --name "$dind" --label org.yorvolabs.project=quire $cache $apparmor -e DOCKER_TLS_CERTDIR= \
	mirror.gcr.io/library/docker:29.9.2-dind@sha256:9e79b879b177fbd72c34376a3dd3d91747da5db49e1f560f76aea59561471977 \
	--registry-mirror=https://mirror.gcr.io >/dev/null
until inside 'docker info' >/dev/null 2>&1; do sleep 1; done
# With the cache, what an earlier run left but its images and build cache
# (Its containers restart with the cached Docker: removed, and the folders their mounts left behind.)
# The agent's image too: install.sh builds it only when there's none, so a cached one would be an
# earlier checkout's (its build layers stay cached).
if [ -n "$cache" ]; then inside 'docker rm -f $(docker ps -aq) >/dev/null 2>&1; docker rmi -f quire-server-agent >/dev/null 2>&1; docker volume prune -af >/dev/null; docker network prune -f >/dev/null; rm -rf /srv/quire /root/blog; true'; fi
inside 'apk add -q --no-cache curl openssl'
# The machine's routes as Ubuntu's ip lists them (busybox's doesn't list every table)
if ! release; then inside 'apk add -q --no-cache iproute2'; fi
# (Nothing else: install.sh needs only what a fresh machine has.)

if want adopt; then
echo '== A site installed by hand before the server (docs/docker.md): it holds ports 80 and 443'
inside 'mkdir -p /srv/quire/sites'
skeleton /srv/quire/sites/demo /srv/quire/sites
inside 'cd /srv/quire/sites/demo && umask 077 && printf "# By hand\nCOMPOSE_FILE=compose.yaml:compose.prod.yaml\nSERVER_NAME=demo.test\nAPP_SECRET=%s\nPOSTGRES_PASSWORD=%s\n" "$(openssl rand -hex 32)" "$(openssl rand -hex 24)" > prod.env'
inside 'cd /srv/quire/sites/demo && { docker compose --env-file prod.env up --detach --wait --build >/tmp/by-hand.log 2>&1 || { tail -n 40 /tmp/by-hand.log; exit 1; }; } && docker compose --env-file prod.env exec -T php bin/console quire:install --no-interaction --title="Made by hand" --admin-email=demo@example.com >/dev/null'
check 'it holds port 443 itself' "inside 'docker port demo-php-1' | grep -q '443/tcp'"
# shellcheck disable=SC2034 # read by a check (eval)
demo_env=$(inside 'cat /srv/quire/sites/demo/prod.env')
fi

echo '== Installing the server with install.sh (it adopts the site)'
docker exec "$dind" mkdir -p /root/quire-server
tar -C "$here" --exclude=./.git --exclude=./vendor --exclude=./var --exclude=./tests -cf - . | docker exec -i "$dind" tar -C /root/quire-server -xf -

if from_release; then
	# The latest release, as a user gets it, but checked by this checkout's install.sh; with root's
	# umask as strict as it gets (cosign runs as a user of its own and must still read the files).
	install='umask 077; sh /root/quire-server/install.sh --yes --test-certificates --no-os-updates --unsupported-os 2>&1'
	# Links: the last release before them (0.4.0 has them), whatever the latest is
	if linking; then install="${install% 2>&1} --version=0.3.1 2>&1"; fi
	# Rollback: the release an update to this checkout rolls back to (its gate is YorvoGate 0.2.2)
	if rollingback; then install="${install% 2>&1} --version=${E2E_ROLLBACK_FROM:-0.5.2} 2>&1"; fi
	check 'a release that doesn'\''t exist, or a version that isn'\''t one, installs nothing' "! inside 'sh /root/quire-server/install.sh --version=0.0.0 --yes --no-os-updates --unsupported-os' && ! inside 'sh /root/quire-server/install.sh \"--version=0.1.0/../..\" --yes --no-os-updates --unsupported-os' && ! inside 'test -e /srv/quire/server'"
else
	install='sh /root/quire-server/install.sh --source=/root/quire-server --yes --test-certificates --no-os-updates --unsupported-os 2>&1'
fi
# The installer with more options
installing() { inside "${install% 2>&1} $* 2>&1"; }
# This checkout's agent (the links part moves the release's server to it later)
if [ -n "$image" ] && ! release; then
	docker save "$image" | docker exec -i "$dind" docker load -q
	inside "docker tag $image quire-server-agent"
fi

# The Docker-in-Docker machine is Alpine: not a supported system, so it takes --unsupported-os.
check 'on a system other than Ubuntu 26.04 LTS or later, nothing installs without --unsupported-os' "! inside 'sh /root/quire-server/install.sh --yes --no-os-updates' && inside 'sh /root/quire-server/install.sh --yes --no-os-updates 2>&1' | grep -q 'runs on Ubuntu 26.04 LTS' && ! inside 'test -e /srv/quire/server'"
if ! from_release; then
# A VPN's route on part of the sites' default range: sites there would lose their traffic to it
inside 'ip route add 10.72.8.0/24 dev eth0'
inside "$install" > "$logs"/install-routed.log || true
check 'a range the machine routes elsewhere is refused before the server starts, with a free one named' "grep -q '10.72.8.0/24 (eth0)' $logs/install-routed.log && grep -q 'again with --site-networks=10.73.0.0/16, which nothing here routes' $logs/install-routed.log && ! grep -q 'Quire Server runs' $logs/install-routed.log && [ -z \"\$(inside 'docker ps -aq --filter label=com.docker.compose.project=quire-server')\" ]"
check 'a range the agent wouldn'\''t take is refused, with why' "installing --site-networks=10.72.1.0/16 | grep -q \"10.72.1.0/16 isn't a network's own address\" && ! inside 'grep -q 10.72.1.0 /srv/quire/server/server.env'"
inside 'ip route del 10.72.8.0/24 dev eth0'
fi
inside "$install" | tee "$logs"/install.log | sed 's/^/    /'
check 'the installer finished' "grep -q 'Quire Server runs' $logs/install.log"
check 'it warned that the system is untested' "grep -q 'going on, as --unsupported-os asks, untested' $logs/install.log"
# What didn't start says why
if ! grep -q 'Quire Server runs' "$logs"/install.log; then inside 'cd /srv/quire/server && docker compose --env-file server.env logs --no-color host-setup gate agent 2>&1 | tail -60' | sed 's/^/    /' || true; fi
check 'the stack is up and healthy' "inside 'quire-server ps --format \"{{.Service}} {{.Health}}\" | grep -q \"agent healthy\"'"
published=$(inside "docker ps --format '{{.Names}} {{.Ports}}'" | grep -c '0.0.0.0' || true)
check 'only the front door publishes ports' "[ $published = 1 ]"
if release; then
check 'the release'\''s signatures were checked' "grep -q 'Its signature checks out' $logs/install.log && grep -q 'Its image'\''s signature checks out too' $logs/install.log"
check 'it runs the release'\''s signed image, by digest' "inside 'quire-server version' | grep -Eq '^Agent: ghcr.io/quirecms/server@sha256:[0-9a-f]{64}\$' && [ \"\$(inside 'docker inspect quire-server-agent-1 --format {{.Config.Image}}')\" = \"\$(inside 'sed -n s/^QUIRE_SERVER_IMAGE=//p /srv/quire/server/server.env')\" ]"
check 'nothing was built on the machine' "[ -z \"\$(inside 'docker images -q quire-server-agent')\" ]"
elif ! linking && ! rollingback; then
check 'it says it was built from a checkout (no release image)' "inside 'quire-server version' | grep -q 'built from a checkout'"
fi
check 'every image of the stack is pinned by digest' "! inside 'cd /srv/quire/server && docker compose --env-file server.env config --images' | grep -v '^quire-server-agent\$' | grep -vq '@sha256:'"
if ! from_release; then
check 'the Docker gate has no network at all' "[ \"\$(inside 'docker inspect quire-server-gate-1 --format \"{{.HostConfig.NetworkMode}}\"')\" = none ]"
check 'only the gate holds Docker'\''s socket (and the updater, when it runs)' "[ \"\$(inside 'docker ps --format \"{{.Names}}\" | xargs docker inspect --format \"{{.Name}} {{range .Mounts}}{{.Source}} {{end}}\"' | grep -c docker.sock)\" = 1 ] && inside 'docker inspect quire-server-gate-1 --format \"{{range .Mounts}}{{.Source}} {{end}}\"' | grep -q docker.sock"
# The gate's admin socket (health and metrics): on the host, root's and gate-monitor's only (59990, as
# server.env sets none); GET only, never Docker's API. A user outside the group can't connect; one in it
# can, once the machine's owner makes the group. The log of the start named who may read it.
admin=/run/quire-gate/admin/admin.sock
check 'the gate'\''s admin socket is root'\''s and its group'\''s only' "[ \"\$(inside 'stat -c \"%a %u %g\" $admin')\" = '660 0 59990' ]"
check 'it answers health and metrics, naming no site, and no Docker' "inside 'curl -sf --unix-socket $admin http://gate/healthz' | grep -qx ok && inside 'curl -sf --unix-socket $admin http://gate/metrics' | grep -q '^yorvogate_build_info' && ! inside 'curl -s --unix-socket $admin http://gate/metrics' | grep -q 'scope=' && [ \"\$(inside 'curl -s -o /dev/null -w %{http_code} -X POST --unix-socket $admin http://gate/metrics')\" = 405 ] && [ \"\$(inside 'curl -s -o /dev/null -w %{http_code} --unix-socket $admin http://gate/v1.47/containers/json')\" = 404 ]"
check 'the start'\''s log says no group has its ID yet, and how to give it' "inside 'quire-server logs host-setup 2>&1' | grep -q 'for the group with ID 59990, which this machine doesn.t have: only root may read it'"
inside 'addgroup -g 59990 gate-monitor && adduser -D -u 1990 -G gate-monitor monitor && adduser -D -u 1991 outsider'
check 'a user outside the group can'\''t connect; a member can' "! inside 'su outsider -s /bin/sh -c \"curl -s --unix-socket $admin http://gate/healthz\"' && inside 'su monitor -s /bin/sh -c \"curl -sf --unix-socket $admin http://gate/healthz\"' | grep -qx ok"
check 'the agent reaches Docker through the gate only' "[ \"\$(inside 'docker inspect quire-server-agent-1 --format \"{{range .Config.Env}}{{println .}}{{end}}\"' | grep ^DOCKER_HOST=)\" = DOCKER_HOST=unix:///run/quire-gate/trusted/trusted.sock ]"
check 'the host was set up for builds' "inside 'docker run --rm -v quire-server_host_facts:/facts:ro alpine:3.22 cat /facts/builder-apparmor' | grep -Eqx 'none|unconfined|yorvogate-buildkit-rootless'"
# The machine's updates (gate/host-updates.sh): this machine has no apt, so nothing is written, and
# the start isn't stopped; status says what it found
check 'the machine'"'"'s updates were looked at, and nothing written on a machine without apt' "inside 'docker run --rm -v quire-server_host_facts:/facts:ro alpine:3.22 cat /facts/host-updates' | grep -qx 'docker_updates=no-apt' && inside '! ls /etc/apt/apt.conf.d/52quire-server-docker' >/dev/null 2>&1"
check 'status says how the machine gets its updates' "inside 'quire-server status' | grep -q '^Machine.s updates: Docker isn.t from Docker.s repository'"
fi
check 'its secrets are root'\''s only' "[ \"\$(inside 'stat -c %a /srv/quire/server/server.env')\" = 600 ] && [ \"\$(inside 'stat -c %a /srv/quire/sites')\" = 700 ]"
check 'the record of its files names only its files, each as installed' "inside 'cd /srv/quire/server && sha256sum -c .installed-files >/dev/null 2>&1' && ! inside 'grep -q installed-files /srv/quire/server/.installed-files'"

resolve='--resolve demo.test:443:127.0.0.1 --resolve jane.test:443:127.0.0.1 --resolve www.jane.test:443:127.0.0.1 --resolve evil.test:443:127.0.0.1'
if want adopt; then
check 'the adopted site is served by the front door, with its data' "inside \"curl -sk $resolve https://demo.test/\" | grep -q 'Made by hand'"
check 'it publishes no ports any more' "[ -z \"\$(inside 'docker port demo-php-1')\" ]"
check 'it keeps its own PostgreSQL, off the server'\''s network' "inside 'docker ps --format \"{{.Names}}\"' | grep -q '^demo-database-1\$' && ! inside 'docker inspect demo-php-1 --format \"{{json .NetworkSettings.Networks}}\"' | grep -q quire-data"
check 'it can'\''t reach the server'\''s PostgreSQL' "! inside 'docker exec demo-php-1 php -r \"exit(@fsockopen(\\\"quire-database\\\", 5432, \\\$e, \\\$m, 3) ? 0 : 1);\"'"
check 'it was backed up first' "inside 'ls /srv/quire/backups/demo/before-server-*.tar'"
check 'its settings as they were are kept (root only)' "[ \"\$(inside 'cat /srv/quire/sites/demo/prod.env.before-server')\" = \"\$demo_env\" ] && [ \"\$(inside 'stat -c %a /srv/quire/sites/demo/prod.env.before-server')\" = 600 ]"
check 'two lines of its prod.env changed' "inside 'grep -c compose.server.yaml /srv/quire/sites/demo/prod.env' | grep -q 1 && inside 'grep -q \"^COMPOSE_PROJECT_NAME='\\''demo'\\''\" /srv/quire/sites/demo/prod.env'"
check 'its image has its own name' "image_names demo-php-1 | grep -q 'quire-sites/demo/php-prod:'"
check 'the adoption is recorded' "inside 'quire-server operations' | grep -q 'site.adopt.*succeeded'"
check 'its versions are recorded in its folder' "inside 'test -f /srv/quire/sites/demo/composer.lock'"
fi

server_env=$(inside 'sha256sum /srv/quire/server/server.env')
inside "$install" > "$logs"/install-again.log || true
check 'running the installer again changes nothing' "grep -q 'installed in /srv/quire/server already' $logs/install-again.log && grep -q 'Quire Server runs' $logs/install-again.log && [ \"\$(inside 'sha256sum /srv/quire/server/server.env')\" = \"$server_env\" ]"
# A release's file changed since: the installer says which, and runs none of it
inside 'cp -p /srv/quire/server/front/Caddyfile /root/Caddyfile.installed && echo "# edited by hand" >> /srv/quire/server/front/Caddyfile'
inside "$install" > "$logs"/install-changed.log 2>&1 && changed_ran=yes || changed_ran=no
# Put back in place, so the running front door reads it too (cp writes a new file, which a
# container that mounts the old one doesn't see)
inside 'cat /root/Caddyfile.installed > /srv/quire/server/front/Caddyfile'
check 'over a changed file, the installer refuses and names it' "[ $changed_ran = no ] && grep -q 'changed since it was installed or updated: front/Caddyfile' $logs/install-changed.log && ! grep -q 'Starting the server' $logs/install-changed.log # $logs/install-changed.log"
if want adopt && ! from_release; then
check 'once a site has its addresses, the installer doesn'\''t change the range' "! installing --site-networks=10.73.0.0/16 > $logs/install-range.log && grep -q 'keep them, so --site-networks can' $logs/install-range.log && [ \"\$(inside 'sha256sum /srv/quire/server/server.env')\" = \"$server_env\" ]"
fi
# As PostgreSQL's superuser, in its container (local connections need the password too: SCRAM only)
postgres_password=$(inside "sed -n 's/^QUIRE_SERVER_POSTGRES_PASSWORD=//p' /srv/quire/server/server.env" | tr -d "'")
pg() { inside "docker exec -e PGPASSWORD=$postgres_password quire-server-database-1 psql -U postgres -Atc \"$1\""; }

if want adopt && ! from_release; then
echo '== Problems reach the owner: once when they start, once when they are over'
# The owner's mailbox: Mailpit, where the agent reaches it (the server's network)
inside 'docker run -d --name mailpit --network quire-data --network-alias mailpit -p 127.0.0.1:8025:8025 axllent/mailpit:v1.33.0@sha256:9b3a463be15354c0f0eba91697d80e3e0d8a5623ef0e627cacc836bc17fd5231 >/dev/null'
# And the owner's webhook: HTTPS, with a certificate from an authority of this run's own, which only
# this run's agent is made to trust (below); it checks each request's signature as a receiver would
whsecret=$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
inside 'mkdir -p /root/hook && cd /root/hook && openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -keyout ca.key -out ca.pem -days 2 -subj "/CN=Quire e2e webhook authority" >/dev/null 2>&1 && openssl req -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -keyout key.pem -out req.csr -subj "/CN=webhook.e2e.test" >/dev/null 2>&1 && printf "subjectAltName=DNS:webhook.e2e.test\n" > ext && openssl x509 -req -in req.csr -CA ca.pem -CAkey ca.key -CAcreateserial -out cert.pem -days 2 -extfile ext >/dev/null 2>&1 && chmod 644 key.pem'
docker cp "$here/tests/e2e/webhook-receiver.py" "$dind:/root/hook/receiver.py"
inside "docker run -d --name webhook --network quire-data --network-alias webhook.e2e.test -e WEBHOOK_SECRET=$whsecret -v /root/hook:/hook:ro python:3.14.10-alpine@sha256:eb2c62658b8d51bff0acc408504b76521d02030de56a8a3c1e830083e89b89d2 python3 /hook/receiver.py /hook/cert.pem /hook/key.pem >/dev/null"
# What the webhook got, one JSON line per request; waits (as mailed) for one with this in it, signed
hooks() { inside 'docker exec webhook cat /tmp/hooks.log 2>/dev/null'; }
hooked() { for _ in $(seq 36); do if hooks | grep -F "$1" | grep -qF '"valid": true'; then return 0; fi; sleep 5; done; return 1; }
inside 'cp -p /srv/quire/server/server.env /root/server.env.before-notify && sed -i -e "s#^QUIRE_SERVER_MAILER_DSN=.*#QUIRE_SERVER_MAILER_DSN=smtp://mailpit:1025#" -e "s#^QUIRE_SERVER_NOTIFY_EMAIL=.*#QUIRE_SERVER_NOTIFY_EMAIL=owner@example.com#" -e "s#^QUIRE_SERVER_NAME=.*#QUIRE_SERVER_NAME=e2e#" /srv/quire/server/server.env && grep -q "^QUIRE_SERVER_NOTIFY_EMAIL=owner@example.com" /srv/quire/server/server.env && quire-server up >/dev/null 2>&1'
# The webhook too: its path is a secret of its own (as Slack's and Discord's are)
inside "sed -i -e 's#^QUIRE_SERVER_NOTIFY_WEBHOOK=.*#QUIRE_SERVER_NOTIFY_WEBHOOK=https://webhook.e2e.test/hooks/path-secret-e2e#' -e 's#^QUIRE_SERVER_NOTIFY_SECRET=.*#QUIRE_SERVER_NOTIFY_SECRET=$whsecret#' /srv/quire/server/server.env && quire-server up >/dev/null 2>&1"
# This agent, as it runs now, trusts the run's authority (recreated, it doesn't any more)
inside 'docker exec -i quire-server-agent-1 sh -c "cat >> /etc/ssl/certs/ca-certificates.crt" < /root/hook/ca.pem'
# Subjects of the mails Mailpit got, one per line
mails() { inside "curl -s 'http://127.0.0.1:8025/api/v1/messages?limit=50'" | tr ',' '\n' | sed -n 's/^"Subject":"\(.*\)"$/\1/p'; }
# Waits (up to 3 minutes: the agent's rounds are a minute apart) for a mail whose subject has this
mailed() { for _ in $(seq 36); do if mails | grep -qF "$1"; then return 0; fi; sleep 5; done; return 1; }
inside 'quire-server notify:test 2>&1' > "$logs"/notify-test.log || true
sed 's/^/    /' "$logs"/notify-test.log
check 'a test notification arrives by email' "grep -q 'Sent: email to owner@example.com' $logs/notify-test.log && mailed 'Quire Server e2e: a test'"
check 'and by webhook, signed, as JSON, to its path' "grep -q 'Sent: webhook to webhook.e2e.test' $logs/notify-test.log && hooked 'Quire Server e2e: a test' && hooks | grep -F 'Quire Server e2e: a test' | grep -qF '\"path\": \"/hooks/path-secret-e2e\", \"type\": \"application/json\"'"
# Last night, as the agent records it: demo's automatic update failed
inside "docker exec -e PGPASSWORD=$postgres_password quire-server-database-1 psql -U postgres -d quire_server -qc \"INSERT INTO server.operation (id, action, site, channel, requested_by, status, error, finished_at) VALUES (gen_random_uuid(), 'site.update', 'demo', 'agent', 'automatic', 'failed', 'planted-error-text', now())\""
check 'the agent tells of it, by itself' "mailed 'Quire Server e2e: The automatic update of demo failed'"
check 'the webhook is told it started, with its key' "hooked '{\"event\": \"started\", \"key\": \"operation:site.update:demo\"}'"
check 'the mail says what to do, and no tool output' "inside \"curl -s 'http://127.0.0.1:8025/api/v1/message/latest'\" > $logs/problem-mail.json && grep -q 'quire-server operations' $logs/problem-mail.json && ! grep -q planted-error-text $logs/problem-mail.json && ! grep -qF \"$postgres_password\" $logs/problem-mail.json"
check 'quire-server status lists it, with its key' "inside 'quire-server status' | grep -q 'The automatic update of demo failed.*key operation:site.update:demo'"
check 'every other command says a problem needs you' "inside 'quire-server site:list 2>&1 >/dev/null' | grep -q '1 problem needs you'"
check 'status reads the front door'\''s certificates' "inside 'quire-server status' | grep -q 'demo.test  certificate until'"
# The owner updates demo by hand, and it works
inside "docker exec -e PGPASSWORD=$postgres_password quire-server-database-1 psql -U postgres -d quire_server -qc \"INSERT INTO server.operation (id, action, site, channel, requested_by, status, finished_at) VALUES (gen_random_uuid(), 'site.update', 'demo', 'cli', 'root', 'succeeded', now())\""
check 'it is told once more when it is over, and only then' "mailed 'Quire Server e2e: Fixed: The automatic update of demo failed' && [ \"\$(mails | grep -cF 'The automatic update of demo failed')\" = 2 ]"
inside 'quire-server status 2>&1' > "$logs"/status-over.log || true
check 'and then nothing needs you' "grep -q '^No problems' $logs/status-over.log && ! inside 'quire-server site:list 2>&1 >/dev/null' | grep -q 'needs you' # $logs/status-over.log"
check 'the webhook is told it was fixed, once' "hooked '{\"event\": \"fixed\", \"key\": \"operation:site.update:demo\"}' && [ \"\$(hooks | grep -cF '\"event\": \"fixed\", \"key\": \"operation:site.update:demo\"')\" = 1 ]"
check 'every request was signed, and the webhook'\''s path is in no log' "! hooks | grep -qF '\"valid\": false' && ! inside 'quire-server logs agent 2>&1' | grep -q path-secret-e2e && ! inside 'quire-server status 2>&1' | grep -q path-secret-e2e && ! inside 'quire-server operations 2>&1' | grep -q path-secret-e2e"
inside 'docker rm -f mailpit webhook >/dev/null && cp -p /root/server.env.before-notify /srv/quire/server/server.env && quire-server up >/dev/null 2>&1'
fi

if linking; then
echo '== A site of a release before links: on the networks every site shares'
inside 'quire-server site:add jane --domain=jane.test --admin-email=jane@example.com --title="Jane" 2>&1' > "$logs"/add-jane.log || true
check 'jane runs on the release' "inside 'quire-server site:list' | grep jane | grep -q running"
# A container's networks and addresses: "<network>=<address> …"
attached() { inside "docker inspect $1 --format '{{range \$name, \$n := .NetworkSettings.Networks}}{{\$name}}={{\$n.IPAddress}} {{end}}'"; }
check 'it is on quire-edge and quire-data, as every site was' "attached jane-php-1 | grep -q quire-edge= && attached jane-php-1 | grep -q quire-data="

echo '== The server moves to this checkout (its files and its agent, as an update replaces them)'
inside 'tar -C /root/quire-server -cf - . | tar -C /srv/quire/server -xf - --no-same-owner'
inside "sed -i 's/^QUIRE_SERVER_IMAGE=.*/QUIRE_SERVER_IMAGE=/' /srv/quire/server/server.env"
inside 'quire-server up 2>&1' > "$logs"/up-links.log || true
# The agent's start moves each site to its link (a few seconds offline each)
inside 'for i in $(seq 150); do quire-server logs agent 2>&1 | grep -q "Automatic updates" && break; sleep 2; done'
inside 'quire-server logs agent 2>&1 | grep -v "^ *$" | tail -8' | sed 's/^/    /'
check 'the agent is this checkout'\''s' "inside 'quire-server version' | grep -q 'built from a checkout'"
check 'jane left the shared networks' "! attached jane-php-1 | grep -Eq 'quire-(edge|data)=' && ! attached jane-worker-1 | grep -Eq 'quire-(edge|data)='"
check 'jane is on its link, its own network at its addresses' "attached jane-php-1 | grep -Eq 'quire-link-jane=10\.72\.0\.(1[6-9]|2[0-9]|3[01]) ' && [ \"\$(inside \"docker network inspect jane_default --format '{{range .IPAM.Config}}{{.Subnet}}{{end}}'\")\" = 10.72.0.32/27 ]"
check 'its link has no way out, and the containers'\'' addresses from .16' "[ \"\$(inside \"docker network inspect quire-link-jane --format '{{.Internal}} {{range .IPAM.Config}}{{.Subnet}} {{.IPRange}}{{end}}'\")\" = 'true 10.72.0.0/27 10.72.0.16/28' ]"
check 'the front door is on it at .2, PostgreSQL at .3 as quire-database' "attached quire-server-front-1 | grep -q 'quire-link-jane=10.72.0.2 ' && attached quire-server-database-1 | grep -q 'quire-link-jane=10.72.0.3 ' && inside \"docker inspect quire-server-database-1 --format '{{(index .NetworkSettings.Networks \\\"quire-link-jane\\\").DNSNames}}'\" | grep -q quire-database"
check 'jane is served with its data, and its role opens its database' "inside \"curl -sk $resolve https://jane.test/\" | grep -q Jane && inside 'docker exec jane-php-1 php bin/console dbal:run-sql -q \"SELECT 1\"'"
check 'it trusts only the front door'\''s address as its proxy' "[ \"\$(inside 'docker exec jane-php-1 printenv SYMFONY_TRUSTED_PROXIES')\" = 10.72.0.2 ]"

echo '== A second site, added on a link of its own'
inside 'quire-server site:add kim --domain=kim.test --admin-email=kim@example.com --title="Kim" 2>&1' > "$logs"/add-kim.log || true
check 'kim runs, on its own link and addresses' "inside 'quire-server site:list' | grep kim | grep -q running && attached kim-php-1 | grep -Eq 'quire-link-kim=10\.72\.0\.(8[0-9]|9[0-5]) ' && attached quire-server-front-1 | grep -q 'quire-link-kim=10.72.0.66 '"
inside 'test -d /srv/quire/sites/kim' || sed 's/^/    /' "$logs"/add-kim.log
docker cp "$here/tests/e2e/try-links.php" "$dind:/root/try-links.php"
inside 'docker cp /root/try-links.php jane-php-1:/app/var/try-links.php'
from_jane() { inside "docker exec jane-php-1 php /app/var/try-links.php $1"; }
kim_link=$(inside "docker inspect kim-php-1 --format '{{(index .NetworkSettings.Networks \"quire-link-kim\").IPAddress}}'" || true)
kim_own=$(inside "docker inspect kim-php-1 --format '{{(index .NetworkSettings.Networks \"kim_default\").IPAddress}}'" || true)
reached=$(from_jane "tcp $kim_link:80 $kim_own:80 edge.kim.test.quire.internal:80 kim-php-1:80 10.72.0.66:443 10.72.0.67:5432 edge.jane.test.quire.internal:80" || true)
echo "$reached" | sed 's/^/    /'
check 'from jane, nothing of kim answers, by address or by name' "[ \"\$(echo \"\$reached\" | head -4 | grep -c ' not reached\$')\" = 4 ]"
check 'nor the front door or PostgreSQL on kim'\''s link' "[ \"\$(echo \"\$reached\" | sed -n 5,6p | grep -c ' not reached\$')\" = 2 ]"
check 'a control: jane reaches itself by its name on its link' "echo \"\$reached\" | grep -qx 'edge.jane.test.quire.internal:80 reached'"
kim_password=$(inside "grep '^QUIRE_DATABASE_PASSWORD=' /srv/quire/sites/kim/prod.env | cut -d\\' -f2")
server_password=$(inside "sed -n 's/^QUIRE_SERVER_DATABASE_PASSWORD=//p' /srv/quire/server/server.env" | tr -d "'")
check 'kim'\''s role, with its real password, is refused from jane' "[ \"\$(from_jane \"login site_kim site_kim $kim_password\")\" = refused ]"
check 'PostgreSQL'\''s superuser, with its real password, is refused from a site' "[ \"\$(from_jane \"login postgres postgres $postgres_password\")\" = refused ]"
check 'so is the server'\''s own role' "[ \"\$(from_jane \"login quire_server quire_server $server_password\")\" = refused ]"
check 'a control: kim'\''s role logs in from kim' "inside 'docker exec kim-php-1 php bin/console dbal:run-sql -q \"SELECT 1\"'"
check 'PostgreSQL reads its rules without an error' "[ \"\$(pg 'SELECT count(*) FROM pg_hba_file_rules WHERE error IS NOT NULL')\" = 0 ]"

echo '== The server'\''s containers made again: the agent, or "quire-server up", puts them back on every link'
recreate() { inside 'cd /srv/quire/server && docker compose --env-file server.env up --detach --wait --force-recreate --no-deps front database >/dev/null 2>&1' || true; }
containers() { inside 'docker inspect --format {{.Id}} quire-server-front-1 quire-server-database-1'; }
on_links() { attached quire-server-front-1 | grep -q 'quire-link-jane=10.72.0.2 ' && attached quire-server-front-1 | grep -q 'quire-link-kim=10.72.0.66 ' && attached quire-server-database-1 | grep -q 'quire-link-jane=10.72.0.3 ' && attached quire-server-database-1 | grep -q 'quire-link-kim=10.72.0.67 '; }
# The agent's state and its last lines, for a check that fails (in its log, which explain prints)
agent_log() { inside 'docker ps -a --filter name=quire-server-agent-1 --format "{{.Names}} {{.Status}}"; docker logs --tail 30 quire-server-agent-1 2>&1' > "$logs"/links-agent.log 2>&1 || true; }
# While the agent runs: they're new containers, on no link, until its round (every minute) puts them
# back. Whether its round came before a look at them is chance, so they're only looked at once back.
before=$(containers)
recreate
check 'made again while the agent runs, the agent puts them back by itself, at its next round' "[ \"\$(containers)\" != \"$before\" ] && for i in \$(seq 24); do on_links && exit 0; sleep 5; done; agent_log; exit 1 # $logs/links-agent.log"
# With the agent stopped (it isn't paused: one paused in its round, the database made again under it,
# was stuck after), nothing puts them back but "quire-server up", which starts it again too.
inside 'docker stop quire-server-agent-1 >/dev/null'
recreate
check 'made again with the agent stopped, they are on no link' "! attached quire-server-front-1 | grep -q quire-link- && ! attached quire-server-database-1 | grep -q quire-link-"
inside 'quire-server up' > "$logs"/links-up.log 2>&1 || true
agent_log
check 'after "up", the front door and PostgreSQL are back on both links, at their addresses' "on_links # $logs/links-up.log $logs/links-agent.log"
check 'both sites are served again' "inside \"curl -sk $resolve https://jane.test/\" | grep -q Jane && inside 'curl -sk --resolve kim.test:443:127.0.0.1 https://kim.test/' | grep -q Kim"

echo '== A network the machine routes on the sites'\'' range (a VPN added later)'
inside 'ip route add 10.72.200.0/24 dev eth0'
check '"quire-server up" names it, with what to do' "inside 'quire-server up 2>&1' | grep -q '^  10.72.200.0/24 (eth0)\$'"
inside 'ip route del 10.72.200.0/24 dev eth0'
check 'and says nothing once it'\''s gone' "! inside 'quire-server up 2>&1' | grep -q 'routes part of the sites'"

echo '== Removing a site takes its link and its login'
inside 'quire-server site:remove kim --yes >/dev/null 2>&1' || true
check 'kim'\''s link is gone, the front door and PostgreSQL off it' "! inside 'docker network ls --format {{.Name}}' | grep -q quire-link-kim && ! attached quire-server-front-1 | grep -q quire-link-kim && ! attached quire-server-database-1 | grep -q quire-link-kim"
check 'its login is gone from PostgreSQL'\''s rules' "[ \"\$(pg \"SELECT count(*) FROM pg_hba_file_rules WHERE 'site_kim' = ANY(user_name)\")\" = 0 ]"
check 'jane is still served' "inside \"curl -sk $resolve https://jane.test/\" | grep -q Jane"
fi

if updating; then
# A release with a Docker gate: the update checks every site's scope with it, from where it unpacked
# the release (0.4.0's updater unpacked it where Docker doesn't see, and every update failed there)
to=${E2E_UPDATE_TO:-0.4.0}
echo "== The server updates itself to Quire Server $to (published, its signatures checked)"
inside 'mkdir -p /srv/quire/server/keys && echo key > /srv/quire/server/keys/blog && chmod 600 /srv/quire/server/keys/blog'
# The key that signs its backups: 0.4.0's updates removed it with the release's files
inside 'mkdir -p -m 700 /srv/quire/server/signing && echo the-signing-key > /srv/quire/server/signing/backups.key && chmod 600 /srv/quire/server/signing/backups.key'
check 'it says a release is available' "inside 'quire-server update --check' | grep -c 'is available (this server runs a build from a checkout)'"
check 'a release that doesn'\''t exist changes nothing' "! inside 'quire-server update --to=0.0.0 --yes' >/dev/null 2>&1 && inside 'quire-server version' | grep -q 'built from a checkout'"
check 'a version that isn'\''t one is refused' "! inside 'quire-server update \"--to=0.1.0/../x\" --yes' >/dev/null 2>&1"

# A release that doesn't start in time (here: the wait cut to a second) is rolled back by itself.
inside 'printf "QUIRE_SERVER_UPDATE_WAIT_SECONDS=1\n" >> /srv/quire/server/server.env'
server_env=$(inside 'sha256sum /srv/quire/server/server.env')
inside "quire-server update --to=$to --yes 2>&1" > "$logs"/update-failed.log || true
sed 's/^/    /' "$logs"/update-failed.log
check 'an update that doesn'\''t start is rolled back' "grep -q 'the server runs as it was' $logs/update-failed.log"
check 'it runs as before: the build from the checkout' "inside 'quire-server version' | grep -q 'built from a checkout' && inside 'quire-server ps --format \"{{.Service}} {{.Health}}\"' | grep -q 'agent healthy'"
check 'its files and settings are as before' "[ \"\$(inside 'sha256sum /srv/quire/server/server.env')\" = \"$server_env\" ] && inside 'grep -q \"^  updater:\" /srv/quire/server/compose.yaml'"
check 'the failed update is recorded' "inside 'quire-server operations' | grep -q 'server.update.*failed'"
check 'no backup is kept of a rolled-back update' "[ -z \"\$(inside 'ls /srv/quire/backups/server 2>/dev/null')\" ]"
inside "sed -i '/^QUIRE_SERVER_UPDATE_WAIT_SECONDS=/d' /srv/quire/server/server.env"

inside "quire-server update --to=$to --yes 2>&1" > "$logs"/update.log || true
sed 's/^/    /' "$logs"/update.log
check 'the update checked the release'\''s signature' "grep -q 'Its signature checks out' $logs/update.log"
check "it runs Quire Server $to, the release's signed image by digest" "inside 'quire-server version' | grep -q \"^Quire Server $to\\\$\" && inside 'quire-server version' | grep -Eq '^Agent: ghcr.io/quirecms/server@sha256:[0-9a-f]{64}\$'"
inside 'quire-server ps --format "{{.Service}} {{.State}} {{.Health}}"' > "$logs"/ps.log 2>&1 || true
sed 's/^/    /' "$logs"/ps.log
check 'every part runs, healthy' "[ \"\$(grep -c ' running' $logs/ps.log)\" = 4 ] && ! grep -Eq 'unhealthy|starting' $logs/ps.log"
check 'it runs the release'\''s files, not a build' "inside 'grep -qx COMPOSE_FILE=compose.yaml /srv/quire/server/server.env || grep -qx \"COMPOSE_FILE='\''compose.yaml'\''\" /srv/quire/server/server.env' && [ -z \"\$(inside 'grep -l build: /srv/quire/server/compose.yaml')\" ]"
check 'its settings, secrets and keys are kept' "inside 'grep -q ^QUIRE_SERVER_POSTGRES_PASSWORD=. /srv/quire/server/server.env' && [ \"\$(inside 'stat -c %a /srv/quire/server/server.env')\" = 600 ] && inside 'grep -qx key /srv/quire/server/keys/blog'"
check 'it was backed up first (root only)' "inside 'ls /srv/quire/backups/server/*/files.tar /srv/quire/backups/server/*/database.dump' && [ \"\$(inside 'stat -c %a /srv/quire/backups/server/*/database.dump')\" = 600 ]"
check 'the update is recorded' "inside 'quire-server operations' | grep -q 'server.update.*succeeded'"
check 'the front door reads the release'\''s files' front_files_match
check 'the key that signs its backups is kept, and in none of its backups' "inside 'grep -qx the-signing-key /srv/quire/server/signing/backups.key' && ! inside 'tar -tf /srv/quire/backups/server/*/files.tar' | grep -q signing/"
check 'nothing of the update is left in the server'\''s folder' "[ -z \"\$(inside 'ls -A /srv/quire/server' | grep '^\.update-')\" ]"
check 'its secrets never reached a command line' "! grep -q \"\$(inside 'sed -n s/^QUIRE_SERVER_POSTGRES_PASSWORD=//p /srv/quire/server/server.env' | tr -d \"'\")\" $logs/update.log"
fi

if release; then
echo '== Adding a site with the release'\''s agent'
inside 'quire-server site:add jane --domain=jane.test --admin-email=jane@example.com --title="Jane" 2>&1' | tee "$logs"/add.log | sed 's/^/    /'
check 'the site runs' "inside 'quire-server site:list' | grep -q running"
check 'it is served through the front door' "inside \"curl -sk $resolve https://jane.test/\" | grep -q Jane"
fi

if backingup; then
echo '== Backups off the server (restic, on S3-compatible storage of its own)'
# The agent's own nightly backups and updates off on this machine: only the checks below make them.
inside "printf 'QUIRE_SERVER_BACKUP_HOUR=off\\nQUIRE_SERVER_UPDATE_HOUR=off\\n' >> /srv/quire/server/server.env && quire-server up >/dev/null 2>&1"
# The storage: rclone's S3 server, on the agent's network only, with a key of its own
inside 'docker run -d --name s3 --network quire-data rclone/rclone:1.71.2 serve s3 --addr :9000 --auth-key e2e-key,e2e-secret /data >/dev/null'
until inside 'docker logs s3 2>&1' | grep -q 'Starting s3 server'; do sleep 1; done
inside 'quire-server site:add jane --domain=jane.test --admin-email=jane@example.com --title="Jane before" 2>&1' > "$logs"/add.log || sed 's/^/    /' "$logs"/add.log
check 'there are none before they are set up' "inside 'quire-server backups jane 2>&1' | grep -q 'backups:setup'"

repository='--repository=s3:http://s3:9000/quire-backups/server-1 --access-key=e2e-key --region=us-east-1'
server_env=$(inside 'sha256sum /srv/quire/server/server.env')
check 'connecting to a repository that isn'\''t there saves nothing' "! inside 'QUIRE_SERVER_BACKUP_SETUP_SECRET_KEY=e2e-secret QUIRE_SERVER_BACKUP_SETUP_PASSWORD=0123456789abcdefghijk quire-server backups:setup $repository --existing --yes 2>&1' | tee $logs/setup-missing.log | grep -q 'are set up' && grep -q 'no backup repository there' $logs/setup-missing.log && [ \"\$(inside 'sha256sum /srv/quire/server/server.env')\" = \"$server_env\" ]"
inside "QUIRE_SERVER_BACKUP_SETUP_SECRET_KEY=e2e-secret quire-server backups:setup $repository --yes 2>&1" | tee "$logs"/setup.log | sed 's/^/    /'
check 'setting them up creates the repository, and shows its password once' "grep -q 'are set up' $logs/setup.log && grep -q 'shown only now' $logs/setup.log"
check 'its settings and password are root'\''s only' "[ \"\$(inside 'stat -c %a /srv/quire/server/server.env')\" = 600 ] && inside 'grep -q ^QUIRE_SERVER_BACKUP_PASSWORD=. /srv/quire/server/server.env'"
password=$(inside "sed -n \"s/^QUIRE_SERVER_BACKUP_PASSWORD='\\(.*\\)'\$/\\1/p\" /srv/quire/server/server.env")
check 'the agent has them' "inside 'quire-server backups jane 2>&1' | grep -q 'No backup of \"jane\" off the server yet'"

# A table of the site's application, outside Quire's schema: its backups have it too
orders() { inside "docker exec $1-php-1 bin/console dbal:run-sql 'SELECT count(*) FROM public.app_order'" 2>/dev/null | grep -oE '[0-9]+' | tail -1; }
inside "docker exec jane-php-1 bin/console dbal:run-sql -q 'CREATE TABLE public.app_order (id int PRIMARY KEY)' && docker exec jane-php-1 bin/console dbal:run-sql -q 'INSERT INTO public.app_order VALUES (1), (2)'" >/dev/null
# What an earlier backup cut short left in the site's container, where 0.3.0 always wrote it
inside "docker exec jane-php-1 sh -c 'echo partial > /tmp/quire-off-server-backup.tar'"
# Google Analytics with the site's own measurement ID: a copy's visits mustn't count as its own
inside 'quire-server site:packages jane add quire/analytics --yes' > "$logs"/backup-analytics.log 2>&1 || sed 's/^/    /' "$logs"/backup-analytics.log
inside 'docker exec jane-php-1 bin/console quire:extension:enable quire-analytics --no-interaction >/dev/null && docker exec jane-php-1 bin/console quire:settings:set quire-analytics.ga4_id G-E2EORIGINAL1 --no-interaction >/dev/null' 2>&1 | sed 's/^/    /'
ga4() { inside "docker exec $1-php-1 bin/console quire:settings:list --no-interaction" 2>/dev/null | grep 'quire-analytics.ga4_id' | grep -o 'G-[A-Z0-9]*' || true; }
check 'jane counts its visits in its own Google Analytics' "[ \"\$(ga4 jane)\" = G-E2EORIGINAL1 ]"
# A mailer of the site's own, with a token (a copy on another server must not send with it)
inside "printf '%s\\n' 'smtp://own:prod-token@mail.own.test:25' | quire-server site:mail jane --set >/dev/null 2>&1" || true
check 'jane sends email with a mailer of its own' "inside 'quire-server site:mail jane' | grep -qF 'smtp://own:(password)@mail.own.test:25'"
# And its code names one too, in its own .env files (which a MAILER_DSN left out of prod.env would let decide)
inside "printf '%s\\n' 'MAILER_DSN=smtp://from-code:code-token@mail.code.test:25' > /srv/quire/sites/jane/.env.prod.local"
inside 'quire-server backups:now 2>&1' | tee "$logs"/now.log | sed 's/^/    /'
check 'every site and the server are backed up off the server' "grep -q 'Backed up off the server: jane, server' $logs/now.log"
check 'each site'\''s backups are listed on their own' "[ \"\$(inside 'quire-server backups jane' | grep -cE '^ +[0-9a-f]{8} ')\" = 1 ] && [ \"\$(inside 'quire-server backups server' | grep -cE '^ +[0-9a-f]{8} ')\" = 1 ]"
check 'what is stored is encrypted (no site data in it as text)' "! inside 'docker exec s3 sh -c \"grep -rl -e site_jane -e \\\"Jane before\\\" /data\"' >/dev/null 2>&1"
check 'its secrets aren'\''t in its log' "! inside \"quire-server operations \$(inside 'quire-server operations' | grep backups.all | head -1 | awk '{print \$1}')\" | grep -q -e e2e-secret -e '$password'"

inside "docker exec jane-php-1 bin/console quire:settings:set site.title 'Jane after'" >/dev/null
inside "docker exec jane-php-1 bin/console dbal:run-sql -q 'INSERT INTO public.app_order VALUES (3)'" >/dev/null
check 'the site changed since its backup' "inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Jane after'"
server_snapshot=$(inside 'quire-server backups server' | grep -oE '^ +[0-9a-f]{8} ' | tr -d ' ' | head -1)
check 'another backup than the site'\''s own isn'\''t restored to it' "inside 'quire-server backups:restore jane --snapshot=$server_snapshot --yes 2>&1' | grep -q 'no such backup' && inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Jane after'"
inside 'quire-server backups:restore jane --yes 2>&1' | tee "$logs"/restore.log | sed 's/^/    /'
check 'restoring it from off the server puts it back as it was' "grep -q 'is as it was on' $logs/restore.log && inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Jane before'"
check 'its application'\''s own tables too' "[ \"\$(orders jane)\" = 2 ]"
check 'restored over itself, it keeps its mailer' "inside 'quire-server site:mail jane' | grep -qF 'smtp://own:(password)@mail.own.test:25'"
check 'the restore is recorded, and it was backed up first' "inside 'quire-server operations' | grep -q 'site.restore.*succeeded' && inside 'ls /srv/quire/backups/jane/before-restore-*.tar'"
check 'nothing of the restore is left on the server' "[ -z \"\$(inside 'ls -d /srv/quire/backups/jane/from-off-server-* /srv/quire/backups/jane/off-server-*.tar 2>/dev/null')\" ]"

echo '== Backups that prove where they come from'
# restic on the repository as anyone with its password would (in the agent's container, which has it)
anyone() { inside "docker exec -e RESTIC_REPOSITORY=s3:http://s3:9000/quire-backups/server-1 -e RESTIC_PASSWORD='$password' -e AWS_ACCESS_KEY_ID=e2e-key -e AWS_SECRET_ACCESS_KEY=e2e-secret -e AWS_DEFAULT_REGION=us-east-1 -e RESTIC_CACHE_DIR=/tmp/anyone quire-server-agent-1 restic $1"; }
public_key=$(inside 'quire-server status' | grep -o 'ed25519:[A-Za-z0-9+/=]*' | head -1)
check 'the server signs its backups: its public key is shown, at setup too' "[ -n '$public_key' ] && tr -d '\n ' < $logs/setup.log | grep -qF '$public_key'"
check 'the list of the backups it made is signed, and backed up' "anyone 'snapshots --json --tag quire-provenance' | grep -q '\"id\"'"
check 'its key is in none of them' "! anyone 'snapshots --json' | grep -q /server/signing && [ \"\$(inside 'stat -c %a /srv/quire/server/signing/backups.key')\" = 600 ]"
# A snapshot under jane's tags, made with the password, newer than jane's own
inside "docker exec quire-server-agent-1 sh -c 'echo planted > /srv/quire/backups/jane/off-server-planted.tar'"
planted=$(anyone 'backup --json --host quire-server --tag quire-site --tag site:jane /srv/quire/backups/jane/off-server-planted.tar' | sed -n 's/.*"snapshot_id":"\([0-9a-f]*\)".*/\1/p')
inside 'rm -f /srv/quire/backups/jane/off-server-planted.tar'
check 'a snapshot someone else made, under the site'\''s tags, is refused' "[ -n '$planted' ] && inside 'quire-server backups:restore jane --snapshot=$planted --yes 2>&1' | tr -s ' \n' ' ' | grep -q 'one this server made' && inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Jane before'"
inside 'quire-server backups:restore jane --yes 2>&1' > "$logs"/restore-latest.log || true
check '"latest" is the newest this server made, not the one planted after it' "grep -q 'is as it was on' $logs/restore-latest.log && inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Jane before'"
anyone "forget $planted" >/dev/null

inside 'quire-server backups:check 2>&1' > "$logs"/check.log || true
check 'the stored data checks out' "grep -q 'The backups check out' $logs/check.log"

server_env=$(inside 'sha256sum /srv/quire/server/server.env')
check 'a wrong password for the repository saves nothing' "inside 'QUIRE_SERVER_BACKUP_SETUP_SECRET_KEY=e2e-secret QUIRE_SERVER_BACKUP_SETUP_PASSWORD=not-the-password-at-all quire-server backups:setup $repository --existing --yes 2>&1' | grep -c 'doesn.t open with this password' && [ \"\$(inside 'sha256sum /srv/quire/server/server.env')\" = \"$server_env\" ]"
# As a server that replaces this one would: the repository, its keys and its password
inside "QUIRE_SERVER_BACKUP_SETUP_SECRET_KEY=e2e-secret QUIRE_SERVER_BACKUP_SETUP_PASSWORD='$password' quire-server backups:setup $repository --existing --yes 2>&1" > "$logs"/setup-existing.log || true
inside 'quire-server backups jane 2>&1' > "$logs"/backups-existing.log || true
check 'another server connects to the repository with its password' "grep -q 'are set up' $logs/setup-existing.log && [ \"\$(grep -cE '^ +[0-9a-f]{8} ' $logs/backups-existing.log)\" -ge 1 ]"

echo '== A site from a backup, as a new site: a copy here, and moved from another server'
# Named apart from jane: a name that nests with another site's ("jane-copy") is refused, before
# anything is made
inside 'quire-server backups:restore jane --as=jane-copy --domain=jane-copy.test --yes 2>&1' > "$logs"/copy-nested.log || true
check 'a copy whose name nests with the site'\''s is refused, before anything is made' "said $logs/copy-nested.log '\"jane-copy\" and the site \"jane\" would nest' && ! inside 'test -e /srv/quire/sites/jane-copy' && ! inside 'quire-server site:list' | grep -q jane-copy # $logs/copy-nested.log"
inside 'quire-server backups:restore jane --as=copy --domain=copy.test --yes 2>&1' | tee "$logs"/copy.log | sed 's/^/    /'
check 'a copy of a site runs from its backup, with its data' "grep -q 'copy\" runs, as \"jane\" was' $logs/copy.log && inside 'curl -sk --resolve copy.test:443:127.0.0.1 https://copy.test/' | grep -q 'Jane before'"
check 'the copy has settings of its own (no secret of the site'\''s)' "[ \"\$(inside \"sed -n 's/^APP_SECRET=//p' /srv/quire/sites/jane/prod.env\")\" != \"\$(inside \"sed -n 's/^APP_SECRET=//p' /srv/quire/sites/copy/prod.env\")\" ] && inside 'quire-server site:list' | grep -qE '^ *copy +.*running'"
check 'with its application'\''s own tables' "[ \"\$(orders copy)\" = 2 ]"
check 'the site itself is untouched' "inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Jane before' && inside 'quire-server site:list' | grep -q 'jane .*running'"
check 'a name taken isn'\''t restored over' "inside 'quire-server backups:restore jane --as=jane --domain=other.test --yes 2>&1' | grep -q 'exists already' && inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Jane before'"
# This machine as a second server, under another name in the same bucket: the first one's backups are another server's.
inside "QUIRE_SERVER_BACKUP_SETUP_SECRET_KEY=e2e-secret QUIRE_SERVER_BACKUP_SETUP_PASSWORD='$password' quire-server backups:setup $repository --existing --host=server-2 --yes >/dev/null 2>&1"
check 'another server'\''s backups are listed by its name' "! inside 'quire-server backups jane' | grep -qE '^ +[0-9a-f]{8} ' && inside 'quire-server backups jane --from-server=quire-server' | grep -qE '^ +[0-9a-f]{8} '"
check 'another server'\''s backups need its public key' "inside 'quire-server backups:restore jane --from-server=quire-server --as=moved --domain=moved.test --yes 2>&1' | tr -s ' \n' ' ' | grep -q 'signed-by' && ! inside 'quire-server site:list' | grep -q moved"
# This server has a mailer of its own now: a copy mustn't get it by default either
inside 'cp -p /srv/quire/server/server.env /root/server.env.before-mailer'
inside "printf '%s' 'smtp://server:server-token@mail.server.test:25' | quire-server settings:set MAILER_DSN >/dev/null 2>&1" || true
inside "quire-server backups:restore jane --from-server=quire-server --signed-by='$public_key' --as=moved --domain=moved.test --yes 2>&1" | tee "$logs"/moved.log | sed 's/^/    /'
check 'a site moves from another server'\''s backups' "grep -q 'moved\" runs' $logs/moved.log && inside 'curl -sk --resolve moved.test:443:127.0.0.1 https://moved.test/' | grep -q 'Jane before'"
check 'the copy sends no email, though this server has a mailer and its backup had one' "grep -q 'It sends no email' $logs/moved.log && inside 'quire-server site:mail moved' | grep -q 'nothing' && ! inside 'grep -qe prod-token -e server-token /srv/quire/sites/moved/prod.env'"
check 'no email is what its containers run with, whatever its own .env files say' "[ \"\$(inside 'docker exec moved-php-1 printenv MAILER_DSN')\" = null://null ] && [ \"\$(inside 'docker exec moved-worker-1 printenv MAILER_DSN')\" = null://null ]"
check 'its token is in none of the restore'\''s output' "! grep -q prod-token $logs/moved.log"
check 'the copy'\''s Google Analytics is off, and the original'\''s as it was' "grep -q 'Its Google Analytics is off' $logs/moved.log && [ -z \"\$(ga4 moved)\" ] && [ \"\$(ga4 jane)\" = G-E2EORIGINAL1 ]"
inside "quire-server backups:restore jane --from-server=quire-server --signed-by='$public_key' --as=kept --domain=kept.test --keep-mailer --keep-analytics --yes 2>&1" > "$logs"/kept.log || sed 's/^/    /' "$logs"/kept.log
check 'with --keep-analytics, a real move keeps it' "[ \"\$(ga4 kept)\" = G-E2EORIGINAL1 ]"
check 'with --keep-mailer, a real move keeps the backup'\''s mailer' "grep -q 'mailer, as asked' $logs/kept.log && inside 'quire-server site:mail kept' | grep -qF 'smtp://own:(password)@mail.own.test:25'"
check '--keep-mailer is refused for a restore over the site itself' "inside 'quire-server backups:restore moved --keep-mailer --yes 2>&1' | grep -q 'are for a restore as a new site'"
inside "quire-server backups:restore jane --from-server=quire-server --signed-by='$public_key' --as=relayed --domain=relayed.test --server-mailer --yes 2>&1" > "$logs"/relayed.log || sed 's/^/    /' "$logs"/relayed.log
check 'with --server-mailer, it gets this server'\''s' "inside 'quire-server site:mail relayed' | grep -qF 'smtp://server:(password)@mail.server.test:25'"
check 'not both' "inside 'quire-server backups:restore jane --from-server=quire-server --as=both --domain=both.test --keep-mailer --server-mailer --yes 2>&1' | grep -q 'not both' && ! inside 'quire-server site:list' | grep -q both"
inside 'quire-server site:remove kept --yes >/dev/null 2>&1; quire-server site:remove relayed --yes >/dev/null 2>&1' || true
inside 'cp -p /root/server.env.before-mailer /srv/quire/server/server.env && quire-server up >/dev/null 2>&1' || true

echo '== A whole server from its backups (as a server that replaces it)'
# The first server's sites, as its last backup lists them (only jane): gone from here first.
inside 'quire-server site:remove jane --yes >/dev/null 2>&1'
inside 'quire-server backups:restore-server --from-server=quire-server --yes 2>&1' | tee "$logs"/restore-server.log | sed 's/^/    /'
# Its key, given once (for "moved"), is trusted for its backups since
check 'every site of the old server is restored, with its name and domains' "grep -Eq 'jane +restored' $logs/restore-server.log && inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Jane before'"
check 'with its application'\''s own tables' "[ \"\$(orders jane)\" = 2 ]"
check 'with its update policy' "inside 'quire-server site:updates jane' | grep -q 'fix a known vulnerability'"
check 'sending no email, as the summary says' "grep -Eq 'jane +restored.*sends email with nothing' $logs/restore-server.log && inside 'quire-server site:mail jane' | grep -q 'nothing'"
check 'a server with no backups is refused' "inside 'quire-server backups:restore-server --from-server=no-such-server --yes 2>&1' | grep -q 'no backup of the server'"

echo '== Backups that survive a stolen server.env: a bucket that keeps what is deleted, proved'
# S3 with versions and Object Lock (versitygw), and the AWS CLI to make its buckets as an owner would
inside 'docker run -d --name locked-s3 --network quire-data --tmpfs /data --tmpfs /versions -e ROOT_ACCESS_KEY=e2e-key -e ROOT_SECRET_KEY=e2e-locked-secret versity/versitygw:v1.10.0@sha256:89cad13cc981986ee284cbafea4613f9533ce6fd5f37a2c96c4c4fb8adb3a316 posix --versioning-dir /versions /data >/dev/null'
s3() { inside "docker run --rm --network quire-data -e AWS_ACCESS_KEY_ID=e2e-key -e AWS_SECRET_ACCESS_KEY=e2e-locked-secret -e AWS_DEFAULT_REGION=us-east-1 amazon/aws-cli:2.31.1@sha256:5006ff9131b0559e277a81ffdce20f90edd7fb2ecc82a3d8e3132939cda28288 --endpoint-url http://locked-s3:7070 $1"; }
until s3 's3api list-buckets' >/dev/null 2>&1; do sleep 1; done
s3 's3api create-bucket --bucket open' >/dev/null
s3 's3api create-bucket --bucket locked --object-lock-enabled-for-bucket' >/dev/null
s3 's3api put-object-lock-configuration --bucket locked --object-lock-configuration ObjectLockEnabled=Enabled,Rule={DefaultRetention={Mode=COMPLIANCE,Days=30}}'
locked_setup() { inside "QUIRE_SERVER_BACKUP_SETUP_SECRET_KEY=e2e-locked-secret quire-server backups:setup --repository=s3:http://locked-s3:7070/$1 --access-key=e2e-key --region=us-east-1 --yes 2>&1" | tr -s ' \n' ' '; }
check 'a bucket that keeps nothing deleted is said to be unprotected, at setup' "locked_setup open/server | grep -q 'aren.t protected: the bucket doesn.t keep versions'"
check 'one with Object Lock is proved protected' "locked_setup locked/server | grep -Eq 'are protected: what.s deleted stays recoverable for (29|30) days'"
inside 'quire-server backups:now >/dev/null 2>&1'
check 'every night says so, and that every backup it made is there' "inside 'quire-server status' | grep -q 'stays recoverable' && inside 'quire-server status' | grep -q 'Every backup this server made and keeps is there'"
# Someone with server.env deletes them all, with its own keys
sleep 2
before=$(inside 'date -u +%Y-%m-%dT%H:%M:%SZ')
sleep 2
s3 's3 rm --recursive --quiet s3://locked/server'
inside 'quire-server backups:now >/dev/null 2>&1' || true
# What "status" says once the agent's next round (a minute at most) has made it a problem
status_says() { for _ in $(seq 24); do if inside 'quire-server status' | tr -s ' \n' ' ' | grep -q "$1"; then return 0; fi; sleep 5; done; return 1; }
check 'that they are gone is a problem, the same night' "status_says 'The backup repository is gone from the bucket, with the [0-9]* backups this server made.*backups:recover'"
inside "quire-server backups:recover --before=$before --yes 2>&1" | tee "$logs"/recover.log | sed 's/^/    /'
check 'they come back as they were, with the server'\''s own keys' "grep -q 'Brought back [1-9][0-9]* file' $logs/recover.log && inside 'quire-server backups jane' | grep -qE '^ +[0-9a-f]{8} ' && inside 'quire-server backups:check 2>&1' | grep -q 'The backups check out'"
inside 'quire-server backups:now >/dev/null 2>&1' || true
check 'and the next night finds them all there' "inside 'quire-server status' | grep -q 'Every backup this server made and keeps is there'"
inside 'docker rm -f locked-s3 >/dev/null'
fi

if upgrading; then
next=${E2E_POSTGRES_NEXT:-19-alpine}
major=${next%%[!0-9]*}
echo "== The server's PostgreSQL upgraded to $major ($next)"
# The agent's nightly updates and backups off on this machine: nothing else runs meanwhile.
inside "printf 'QUIRE_SERVER_UPDATE_HOUR=off\\nQUIRE_SERVER_BACKUP_HOUR=off\\n' >> /srv/quire/server/server.env && quire-server up >/dev/null 2>&1"
inside 'quire-server site:add jane --domain=jane.test --admin-email=jane@example.com --title="Jane" 2>&1' > "$logs"/add.log || sed 's/^/    /' "$logs"/add.log
inside "docker exec jane-php-1 bin/console quire:settings:set site.title 'Jane before'" >/dev/null
title() { inside "curl -sk $resolve https://jane.test/" | grep -q "$1"; }
check 'a site runs on the server'\''s PostgreSQL 18' "title 'Jane before' && pg 'SHOW server_version' | grep -q '^18\\.'"
check 'this release runs only 18: there is nothing to upgrade to' "inside 'quire-server database:upgrade --check' | grep -c 'newest this release runs'"

# The next major, as a release would name it: pinned by digest
inside "docker pull -q postgres:$next >/dev/null"
digest=$(inside "docker image inspect postgres:$next --format '{{index .RepoDigests 0}}'" | sed 's/^postgres@//')
inside "printf 'services:\\n  database:\\n    image: postgres:%s@%s\\n' '$next' '$digest' > /srv/quire/server/database/postgres-$major.yaml"
check "the release runs $major too, and says so" "inside 'quire-server database:upgrade --check' | grep -c -- '--to=$major'"

check "a site whose runtime has older PostgreSQL tools isn't upgraded from (its backups would fail)" "inside 'quire-server database:upgrade --yes 2>&1' | tr -s ' \\n' ' ' | grep -c 'their backups would fail' && pg 'SHOW server_version' | grep -q '^18\\.'"
# Quire's runtime ships PostgreSQL 18's tools today: from here on, the site stands for one built on a
# runtime with $major's (only what it says its version is changes; nothing below backs it up on $major)
printf '#!/bin/sh\n[ "$1" = --version ] && echo "pg_dump (PostgreSQL) %s.0" && exit 0\nexec /usr/local/bin/pg_dump.real "$@"\n' "$major" > "$logs"/pg_dump
docker cp "$logs"/pg_dump "$dind:/root/pg_dump"
# Written from inside, as root: the site's containers drop every capability, so root changes only
# files it owns (a file put there by "docker cp" keeps its owner from outside).
inside 'docker exec -u root jane-php-1 mv /usr/local/bin/pg_dump /usr/local/bin/pg_dump.real && docker exec -i -u root jane-php-1 sh -c "cat > /usr/local/bin/pg_dump && chmod 755 /usr/local/bin/pg_dump" < /root/pg_dump'
check "a site built on a runtime with $major's tools says so" "inside 'docker exec jane-php-1 pg_dump --version' | grep -q \"PostgreSQL) $major\""

pg 'CREATE TABLE stray (id int)' >/dev/null
check 'a table in PostgreSQL'\''s own database is refused, nothing changed' "inside 'quire-server database:upgrade --yes 2>&1' | grep -c 'holds tables' && title 'Jane before' && pg 'SHOW server_version' | grep -q '^18\\.'"
pg 'DROP TABLE stray' >/dev/null

# Something holding a connection the copy wouldn't see the writes of: from inside PostgreSQL's container
inside "docker exec -d -e PGPASSWORD=$postgres_password quire-server-database-1 psql -U postgres -c 'SELECT pg_sleep(900)'"
sleep 2
inside 'quire-server database:upgrade --yes 2>&1' > "$logs"/upgrade-busy.log || true
sed 's/^/    /' "$logs"/upgrade-busy.log
check 'an upgrade that fails is rolled back by itself' "grep -q 'Something still uses' $logs/upgrade-busy.log && grep -q 'the server runs as it was' $logs/upgrade-busy.log"
check 'the server and the site run as before, on 18' "pg 'SHOW server_version' | grep -q '^18\\.' && title 'Jane before' && inside 'quire-server site:list' | grep -q 'jane .*running' && inside 'quire-server ps --format \"{{.Service}} {{.Health}}\"' | grep -q 'agent healthy'"
check 'its unfinished copy is gone' "[ \"\$(inside 'docker run --rm -v quire-server_database_data:/v alpine ls /v')\" = 18 ] && ! inside 'docker ps -a --format {{.Names}}' | grep -q database-upgrade"
pg "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE query LIKE '%pg_sleep(900)%' AND pid <> pg_backend_pid()" >/dev/null

inside "quire-server database:upgrade --to=$major --yes 2>&1" > "$logs"/upgrade.log || true
sed 's/^/    /' "$logs"/upgrade.log
check "it runs PostgreSQL $major" "pg 'SHOW server_version' | grep -q '^$major' && inside 'grep -q postgres-$major.yaml /srv/quire/server/server.env'"
check 'the copy was checked against the original' "grep -Eq 'The same in both: the roles and their rights, [0-9]+ databases' $logs/upgrade.log"
check 'the site runs with its data' "title 'Jane before' && inside 'quire-server site:list' | grep -q 'jane .*running'"
inside "docker exec jane-php-1 bin/console quire:settings:set site.title 'Jane after'" >/dev/null
check 'and writes to it' "title 'Jane after'"
docker cp "$here/tests/e2e/try-databases.php" "$dind:/root/try-databases.php"
inside 'docker cp /root/try-databases.php jane-php-1:/app/var/try-databases.php'
check 'its role is still refused the server'\''s databases' "[ \"\$(inside 'docker exec jane-php-1 php /app/var/try-databases.php' | grep -Ec ': (refused|denied)\$')\" = 3 ]"
check 'the agent runs, with its registry' "inside 'quire-server ps --format \"{{.Service}} {{.Health}}\"' | grep -q 'agent healthy' && inside 'quire-server operations' | grep -q 'server.database-upgrade.*succeeded'"
check "18's data stays, beside $major's" "[ \"\$(inside 'docker run --rm -v quire-server_database_data:/v alpine ls /v' | tr '\\n' ' ')\" = \"18 $major \" ]"
check 'its record is root'\''s only' "[ \"\$(inside 'stat -c %a /srv/quire/backups/database/*/upgrade.json' | sort -u)\" = 600 ]"
check 'its secrets never reached its log' "! grep -q \"\$(inside 'sed -n s/^QUIRE_SERVER_POSTGRES_PASSWORD=//p /srv/quire/server/server.env' | tr -d \"'\")\" $logs/upgrade.log"
inside 'quire-server down >/dev/null 2>&1 && quire-server up >/dev/null 2>&1'
check "the server starts on $major again" "pg 'SHOW server_version' | grep -q '^$major' && title 'Jane after'"
# As if the machine had stopped right after the switch: its record says "switched", the agent didn't
# start, the site ran (it starts by itself) and wrote to the new major
inside "sed -i 's/\"state\": \"done\"/\"state\": \"switched\"/' /srv/quire/backups/database/*/upgrade.json && docker stop quire-server-agent-1 >/dev/null"
# Changed by hand, the record isn't the updater's own any more: nothing is taken from it
check 'a record the updater didn'\''t seal isn'\''t taken' "inside 'quire-server database:upgrade --recover 2>&1' | grep -c 'No upgrade was cut short'"
# Sealed as the updater seals it: what a real cut-short upgrade leaves
inside 'for record in /srv/quire/backups/database/*/upgrade.json; do printf "upgrade.json %s\n" "$(sha256sum "$record" | cut -d " " -f 1)" | openssl dgst -sha256 -hmac "$(cat /srv/quire/server/.updater-key)" -r | cut -d " " -f 1 > "${record%/upgrade.json}/.seal"; done && ls /srv/quire/backups/database/*/.seal >/dev/null'
inside "docker exec jane-php-1 bin/console quire:settings:set site.title 'Jane meanwhile'" >/dev/null
inside 'quire-server database:upgrade --recover 2>&1' > "$logs"/recover.log || true
sed 's/^/    /' "$logs"/recover.log
check "an upgrade cut short after the switch is finished on $major, with what the site wrote since" "grep -q 'The upgrade is finished' $logs/recover.log && pg 'SHOW server_version' | grep -q '^$major' && title 'Jane meanwhile' && inside 'quire-server ps --format \"{{.Service}} {{.Health}}\"' | grep -q 'agent healthy' && [ \"\$(inside 'docker run --rm -v quire-server_database_data:/v alpine ls /v' | tr '\\n' ' ')\" = \"18 $major \" ]"
inside "docker exec jane-php-1 bin/console quire:settings:set site.title 'Jane after'" >/dev/null

inside 'quire-server database:upgrade --undo --yes 2>&1' > "$logs"/undo.log || true
sed 's/^/    /' "$logs"/undo.log
check 'undoing it runs 18 again, with its data as the upgrade left it' "pg 'SHOW server_version' | grep -q '^18\\.' && title 'Jane before' && inside 'quire-server site:list' | grep -q 'jane .*running'"
inside "quire-server database:upgrade --to=$major --yes 2>&1" > "$logs"/upgrade-again.log || true
check 'upgrading again starts from a fresh copy, the earlier one kept aside' "grep -q 'from an earlier upgrade is kept as' $logs/upgrade-again.log && pg 'SHOW server_version' | grep -q '^$major' && title 'Jane before' && inside 'docker run --rm -v quire-server_database_data:/v alpine ls /v' | grep -q \"^$major\\.before-\""
inside 'quire-server database:upgrade --clean --yes 2>&1' | sed 's/^/    /'
check "cleaning removes 18's data, and what was kept aside" "[ \"\$(inside 'docker run --rm -v quire-server_database_data:/v alpine ls /v')\" = $major ]"
check 'after that, it can'\''t be undone' "inside 'quire-server database:upgrade --undo --yes 2>&1' | grep -c 'data isn.t there any more' && pg 'SHOW server_version' | grep -q '^$major'"
fi

if want sites; then
# The agent's nightly updates off on this machine: only the checks below update the site.
inside "printf 'QUIRE_SERVER_UPDATE_HOUR=off\\n' >> /srv/quire/server/server.env && quire-server up >/dev/null 2>&1"
check 'automatic updates can be off for the whole server' "inside 'quire-server logs agent' | grep -q 'Automatic updates: off on this server'"
check '"down -v" is refused: the server'\''s data stays' "inside 'quire-server down -v 2>&1' | grep -q 'keeps the server.s data' && inside 'quire-server ps --format \"{{.Service}} {{.Health}}\"' | grep -q 'database healthy'"
# Another program took ports 80 and 443 while the front door was gone, then let them go
inside 'docker rm -f quire-server-front-1 >/dev/null && docker run -d --name other-web -p 80:80 -p 443:443 alpine:3.22 sleep 1d >/dev/null'
inside 'quire-server up >/dev/null 2>&1' || true
inside 'docker rm -f other-web >/dev/null'
inside 'quire-server up 2>&1' > "$logs"/up-after-ports.log || true
check 'after a port conflict, "up" gets the front door its ports back' "grep -q 'starting it again' $logs/up-after-ports.log && inside 'docker port quire-server-front-1 443'"
echo '== Adding a site (a few minutes: it is built)'
# Its third domain is one public DNS knows: it names 127.0.0.1, the front door itself (as a real domain names the server).
# It's on Quire 0.3, not the server's default, as a site made before it: site:packages below adds the
# quire/analytics that fits it (not Packagist's newest, for 0.4), then moves it back to an older release.
inside 'quire-server site:add jane --domain=jane.test --domain=www.jane.test --domain=jane.127.0.0.1.sslip.io --admin-email=jane@example.com --title="Jane" --quire-version=^0.3 2>&1' | tee "$logs"/add.log | sed 's/^/    /'
check 'the site runs' "inside 'quire-server site:list' | grep -q running"
check 'a password was shown once (no email server)' "grep -q 'signs in with the password' $logs/add.log"
cache=$(inside 'du -sm "$(docker volume inspect --format "{{.Mountpoint}}" quire-buildkit-jane-state)" | cut -f1' || echo unknown)
echo "    its build cache: $cache MB"
check 'its builder runs only while it builds: stopped, its cache trimmed (to 512 MB)' "[ \"\$(inside \"docker inspect quire-buildkit-jane --format '{{.State.Running}}'\")\" = false ] && [ \"$cache\" -le 600 ] 2>/dev/null"

check 'HTTPS through the front door' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
check 'its second domain too' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://www.jane.test/_quire/health\")\" = 200 ]"
check 'HTTP redirects to HTTPS' "inside \"curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -H 'Host: jane.test' http://127.0.0.1/\" | grep -q '308 https://jane.test/'"
check 'a domain with no site says so over HTTP, rather than redirecting' "[ \"\$(inside \"curl -s -w ' %{http_code}' -H 'Host: shop.test' http://127.0.0.1/\")\" = 'No site here 404' ]"
check 'a forged Host header gets 421, not another container' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' -H 'Host: quire-database' https://jane.test/\")\" = 421 ]"
check 'a Host other than the TLS name gets 421' "[ \"\$(inside \"curl -sk --resolve www.jane.test:443:127.0.0.1 -o /dev/null -w '%{http_code}' -H 'Host: jane.test' https://www.jane.test/\")\" = 421 ]"
check 'an unknown domain gets no certificate' "! inside \"curl -sk $resolve -o /dev/null https://evil.test/\""
check 'the front door reads the host'\''s files, and status finds the release'\''s' 'front_files_match && no_drift'
# the visit log holds no visitor's full address, not even one a request says it forwards for,
# and it has a set size whatever the machine's Docker defaults are
inside "curl -sk $resolve -o /dev/null -H 'X-Forwarded-For: 203.0.113.77' -H 'Forwarded: for=203.0.113.77' https://jane.test/" || true
front_log() { inside 'docker logs quire-server-front-1 2>&1'; }
# The machine's containers' addresses: a site Caddy can't reach yet is named by its address in the
# message, the server's own, not a visitor's.
own_addresses() { inside "docker ps -aq | xargs docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}} {{end}}'" | tr ' ' '\n' | grep -v '^$' || true; }
# Full addresses anywhere in the log but the loopback's, and which of them are the containers'
full_addresses() { printf '%s\n' "$1" | { grep -Eo '([0-9]{1,3}\.){3}[0-9]{1,3}' || true; } | { grep -Ev '^127\.0\.0\.1$|\.0$' || true; } | sort -u; }
# Every line of the front door's, not only visits. The fields naming the client are always the
# visitor's: a full address there fails, whoever it is. Elsewhere only the machine's containers' may be
# whole. Whatever is found is said, for CI's log.
masked() {
	# Under "set -e", an assignment whose grep finds nothing would end the check silently: "|| true".
	log=$(front_log) || { echo "the front door's log can't be read:"; printf '%s\n' "$log" | tail -3; return 1; }
	visits=$(printf '%s\n' "$log" | grep '"http.log.access') || { echo 'no visits logged'; return 1; }
	printf '%s\n' "$visits" | grep -Eq '"remote_ip":"([0-9]+\.){3}0"' || { echo 'no visit by its network:'; printf '%s\n' "$visits" | tail -3; return 1; }
	clients=$(printf '%s\n' "$log" | grep -E '"(remote|client)_ip":"([0-9]+\.){3}([1-9][0-9]*|0[0-9]+)"' || true)
	if [ -n "$clients" ]; then echo 'a client field holds a full address:'; printf '%s\n' "$clients" | head -3 | cut -c1-600; return 1; fi
	leaked=$(full_addresses "$log" | grep -vxF "$(own_addresses || true; echo 127.0.0.1)" || true)
	[ -z "$leaked" ] && return 0
	echo "full addresses in the front door's log: $(printf '%s ' "$leaked" | tr '\n' ' ')"
	for address in $leaked; do printf '%s\n' "$log" | grep -F "$address" | head -2 | cut -c1-600; done
	return 1
}
# What the check leaves out, said in passing runs too: each is the server's own (an upstream, by its
# lines below), or a leak to fix in the Caddyfile.
ignored() {
	log=$(front_log) || return 0
	for address in $(full_addresses "$log" | grep -xF "$(own_addresses)" || true); do
		echo "ignored (own container): $address"
		printf '%s\n' "$log" | grep -F "$address" | head -2 | cut -c1-600
	done
}
ignored | sed 's/^/    /'
check 'the front door logs visits by network only, without forwarded addresses' masked
check 'its log is capped: 3 files of 10 MB' "[ \"\$(inside \"docker inspect quire-server-front-1 --format '{{.HostConfig.LogConfig.Type}} {{index .HostConfig.LogConfig.Config \\\"max-size\\\"}} {{index .HostConfig.LogConfig.Config \\\"max-file\\\"}}'\")\" = 'local 10m 3' ]"
check 'the site publishes no ports' "[ -z \"\$(inside 'docker port jane-php-1')\" ]"
caps=$(inside "docker inspect jane-php-1 jane-worker-1 --format '{{.HostConfig.CapDrop}} {{.HostConfig.CapAdd}} {{.HostConfig.SecurityOpt}}'" || true)
echo "$caps" | sed 's/^/    /'
# seccomp=builtin: Docker's built-in profile, which the gate writes into every site container (YorvoGate 0.3)
check 'the site runs without capabilities (the web one: only to bind port 80), under Docker'\''s seccomp profile' "[ \"\$(echo \"\$caps\" | head -1)\" = '[ALL] [CAP_NET_BIND_SERVICE] [no-new-privileges=true seccomp=builtin]' ] && [ \"\$(echo \"\$caps\" | tail -1)\" = '[ALL] [] [no-new-privileges=true seccomp=builtin]' ]"
check 'the site has no own PostgreSQL (the shared one)' "! inside 'docker ps --format \"{{.Names}}\"' | grep -q jane-database"
check 'its role opens its database' "inside 'docker exec jane-php-1 php bin/console dbal:run-sql -q \"SELECT 1\"'"
# Its database connections: 4 PHP threads, its role's limit and idle timeout, PostgreSQL sized
# for this machine's memory
check 'its php runs 4 PHP threads (not 2 a CPU)' "inside 'docker logs jane-php-1 2>&1' | grep 'FrankenPHP started' | tail -1 | grep -q '\"worker_threads\":4,'"
check 'its role: 16 connections, idle sessions end after 11 minutes' "[ \"\$(pg \"SELECT rolconnlimit FROM pg_roles WHERE rolname = 'site_jane'\")\" = 16 ] && pg \"SELECT array_to_string(rolconfig, ',') FROM pg_roles WHERE rolname = 'site_jane'\" | grep -q 'idle_session_timeout=11min'"
sized=$(inside '. /srv/quire/server/bin/database-connections.sh && database_connections' || echo unknown)
echo "    PostgreSQL's connections for this machine: $sized"
check 'PostgreSQL takes the connections sized for the machine, as server.env says' "[ \"\$(pg 'SHOW max_connections')\" = \"$sized\" ] && inside 'grep -qx QUIRE_SERVER_DATABASE_CONNECTIONS=$sized /srv/quire/server/server.env'"
check 'with the site visited, its role holds at most 1 + 4 connections' "inside \"curl -sk $resolve -o /dev/null https://jane.test/\" && [ \"\$(pg \"SELECT count(*) FROM pg_stat_activity WHERE usename = 'site_jane'\")\" -le 5 ]"
# jane's php started again, until it's healthy (3 minutes at most)
restart_jane_php() {
	inside 'docker restart jane-php-1' >/dev/null
	for _ in $(seq 180); do
		[ "$(inside "docker inspect jane-php-1 --format '{{.State.Health.Status}}'")" = healthy ] && return 0
		sleep 1
	done
	return 1
}
# An idle session ends (here after 5 s, so the test doesn't wait 11 minutes): only the job worker's
# stays, which asks for jobs every second. Then back to 11 minutes, and php started again with it.
pg "ALTER ROLE site_jane SET idle_session_timeout = '5s'" >/dev/null
restart_jane_php
inside "curl -sk $resolve -o /dev/null https://jane.test/" || true
sleep 8
idle=$(pg "SELECT count(*) FROM pg_stat_activity WHERE usename = 'site_jane'" || echo unknown)
echo "    its connections after 8 idle seconds: $idle"
check 'a quiet site gives its PHP connections back (only the job worker keeps one)' "[ \"$idle\" = 1 ]"
pg "ALTER ROLE site_jane SET idle_session_timeout = '11min'" >/dev/null
restart_jane_php
check 'and it answers as before' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
# Memory running out: the server's own are the last the kernel stops; a new site isn't built
# without room for it
oom() { inside "cat /proc/\$(docker inspect --format '{{.State.Pid}}' $1)/oom_score_adj"; }
backend=$(inside "pgrep -P \$(docker inspect --format '{{.State.Pid}}' quire-server-database-1) | head -1" || echo none)
check 'PostgreSQL is the last the kernel stops, its backends too (-900)' "[ \"\$(oom quire-server-database-1)\" = -900 ] && [ \"\$(inside 'cat /proc/$backend/oom_score_adj')\" = -900 ]"
check 'then the agent, the gate and the front door (-500); a site'\''s containers first (0)' "[ \"\$(oom quire-server-agent-1) \$(oom quire-server-gate-1) \$(oom quire-server-front-1) \$(oom jane-php-1)\" = '-500 -500 -500 0' ]"
inside 'cp -p /srv/quire/server/server.env /root/server.env.before && sed -i "/^QUIRE_SERVER_BUILD_MEMORY_MB=/d" /srv/quire/server/server.env && echo QUIRE_SERVER_BUILD_MEMORY_MB=10000000 >> /srv/quire/server/server.env && quire-server up >/dev/null 2>&1'
refused=$(inside 'quire-server site:add tiny --domain=tiny.test --admin-email=tiny@example.com 2>&1' || true)
echo "$refused" | sed 's/^/    /' | head -4
check 'a new site isn'\''t built on a machine without room for it, and nothing is left' "echo \"\$refused\" | grep -q 'of memory free: building a new site takes about' && ! inside 'quire-server site:list' | grep -q tiny && ! inside 'test -e /srv/quire/sites/tiny'"
inside 'cp -p /root/server.env.before /srv/quire/server/server.env && rm /root/server.env.before && quire-server up >/dev/null 2>&1'
docker cp "$here/tests/e2e/try-databases.php" "$dind:/root/try-databases.php"
inside 'docker cp /root/try-databases.php jane-php-1:/app/var/try-databases.php'
tried=$(inside 'docker exec jane-php-1 php /app/var/try-databases.php' || true)
echo "$tried" | sed 's/^/    /'
check 'its role is refused the server'\''s databases (with its real password)' "[ \"\$(echo \"\$tried\" | grep -Ec ': (refused|denied)\$')\" = 3 ]"
check 'the site has no way to Docker (no socket, no gate on its networks)' "! inside 'docker inspect jane-php-1 jane-worker-1 --format \"{{range .Mounts}}{{.Source}} {{.Name}} {{end}}\"' | grep -Eq 'docker.sock|gate_'"
# The gate holds what Docker receives for the site even where the Compose policy would miss something:
# requests sent straight to the site's socket, as its Compose's are (in the agent, which mounts them).
site_docker() { inside "docker exec quire-server-agent-1 env DOCKER_HOST=unix:///run/quire-gate/sites/jane.sock docker $1 2>&1"; }
# On the site's own network: the gate refuses Docker's default one (a container joins its scope's networks)
own='--network jane_default --label com.docker.compose.project=jane --cap-drop ALL --security-opt no-new-privileges --memory 64m --pids-limit 64'
check 'the gate: a container as the policy allows it starts (a control)' "site_docker 'run --rm --name jane-probe $own alpine:3.22 true'"
check 'the gate: a privileged container is refused' "site_docker 'run --rm --name jane-probe $own --privileged alpine:3.22 true' | grep -qi privileged"
check 'the gate: the host'\''s files are refused' "! site_docker 'run --rm --name jane-probe $own -v /:/host alpine:3.22 true' >/dev/null && ! site_docker 'volume create --label com.docker.compose.project=jane --opt type=none --opt o=bind --opt device=/ jane_host' >/dev/null"
check 'the gate: a capability the policy doesn'\''t give is refused' "site_docker 'run --rm --name jane-probe $own --cap-add SYS_ADMIN alpine:3.22 true' | grep -qi SYS_ADMIN"
check 'the gate: the host'\''s namespaces are refused' "! site_docker 'run --rm --name jane-probe $own --pid host alpine:3.22 true' >/dev/null"
check 'the gate: another project'\''s name is refused' "! site_docker 'run --rm --name other-probe --label com.docker.compose.project=other --cap-drop ALL --security-opt no-new-privileges --memory 64m --pids-limit 64 alpine:3.22 true' >/dev/null"
check 'the gate: the server'\''s own containers aren'\''t there for a site' "site_docker 'exec quire-server-database-1 id' | grep -q 'No such container' && site_docker 'container inspect quire-server-agent-1' | grep -q 'No such container'"
check 'the gate: a shell in the site'\''s builder is refused (it may only build)' "site_docker 'exec quire-buildkit-jane id' | grep -q 'dial-stdio'"
check 'the gate: an image can'\''t be pushed' "! site_docker 'push quire-sites/jane/php-prod' >/dev/null"
check 'the gate: an image can'\''t be named in another'\''s place' "! site_docker 'tag quire-sites/jane/php-prod quire-sites/other/php-prod' >/dev/null && ! site_docker 'tag quire-sites/jane/php-prod quire-server-agent:latest' >/dev/null"
check 'the site'\''s build ran on its own socket, its image loaded there' "inside 'quire-server logs gate' | grep '\"scope\":\"jane\"' | grep -q '\"endpoint\":\"image.load\"'"
builder=$(inside "docker inspect quire-buildkit-jane --format '{{.HostConfig.Privileged}} {{.Config.User}} {{.HostConfig.CapAdd}} {{.HostConfig.NetworkMode}}'" || true)
echo "    builder: $builder"
check 'its builder is rootless: not privileged, user 1000, no capabilities, on the sandbox network' "[ \"\$builder\" = 'false 1000:1000 [] quire-sandbox' ]"
check 'its settings are root'\''s only' "[ \"\$(inside 'stat -c %a /srv/quire/sites/jane/prod.env')\" = 600 ]"
check 'the operation is recorded' "inside 'quire-server operations' | grep -q 'site.add.*succeeded'"
operation=$(inside 'quire-server operations' | grep site.add | head -1 | awk '{print $1}')
password=$(inside "grep '^QUIRE_DATABASE_PASSWORD=' /srv/quire/sites/jane/prod.env | cut -d\\' -f2")
check 'its log has the steps, and no secret' "inside 'quire-server operations $operation' | grep -q 'Opening it to visitors' && ! inside 'quire-server operations $operation' | grep -q '$password'"

echo '== Updating the site'
check 'its versions are recorded in its folder' "inside 'test -f /srv/quire/sites/jane/composer.lock'"
check 'the front door says "back in a moment" while a site is down' "inside 'docker stop jane-php-1 >/dev/null' && inside \"curl -sk $resolve -D- https://jane.test/\" | grep -q '^HTTP/2 503' && inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Back in a moment'; inside 'docker start jane-php-1 >/dev/null; sleep 15'"
# An update replaces the release's files, the front door's among them: it still finds its page.
# (Their bytes are the same, so "up" leaves the front door as it is, on the old files.)
inside 'cd /srv/quire/server && cp -Rp front /root/front.new && rm -rf front && mv /root/front.new front && quire-server up >/dev/null 2>&1'
check 'and still does once an update replaced its files' "inside 'docker stop jane-php-1 >/dev/null' && inside \"curl -sk $resolve -D- https://jane.test/\" | grep -q '^HTTP/2 503' && inside \"curl -sk $resolve https://jane.test/\" | grep -q 'Back in a moment'; inside 'docker start jane-php-1 >/dev/null; sleep 15'"
check 'with a domain public DNS knows too, not a loop to the front door itself' "inside 'docker stop jane-php-1 >/dev/null' && [ \"\$(inside \"curl -sk --resolve jane.127.0.0.1.sslip.io:443:127.0.0.1 -o /dev/null -w '%{http_code}' https://jane.127.0.0.1.sslip.io/\")\" = 503 ]; inside 'docker start jane-php-1 >/dev/null; sleep 15'"
# An older Symfony YAML with a known vulnerability, as if the site had been made a while ago: built and
# running. (Composer refuses such versions: --no-blocking, only here, to make the site an old one.)
inside 'docker exec quire-server-agent-1 composer update symfony/yaml --with=symfony/yaml:8.1.0 --with-all-dependencies --no-blocking --no-install --no-scripts --no-plugins --ignore-platform-req=ext-* --no-interaction -q --working-dir=/srv/quire/sites/jane' 2>&1 | sed 's/^/    /'
inside 'cd /srv/quire/sites/jane && docker compose --env-file prod.env up --detach --wait --build > /root/rebuild.log 2>&1 || { tail -40 /root/rebuild.log; docker compose --env-file prod.env ps -a; docker compose --env-file prod.env logs --tail 30; exit 1; }'
check 'it runs an older symfony/yaml' "inside 'grep -A1 \"\\\"name\\\": \\\"symfony/yaml\\\"\" /srv/quire/sites/jane/composer.lock' | grep -q '\"v8.1.0\"'"
check 'the audit finds its vulnerability' "inside 'quire-server site:audit jane 2>&1' | grep -q 'symfony/yaml'"
inside 'quire-server site:update jane --dry-run 2>&1' | tee "$logs"/plan.log | sed 's/^/    /'
check 'the plan shows the update fixes it, and changes nothing' "grep -q 'Fixes symfony/yaml' $logs/plan.log && grep -q 'Nothing changed' $logs/plan.log && inside 'grep -A1 \"\\\"name\\\": \\\"symfony/yaml\\\"\" /srv/quire/sites/jane/composer.lock' | grep -q '\"v8.1.0\"'"
# A table of the site's own, beside Quire's schema
site_sql 'CREATE TABLE public.post (id int PRIMARY KEY)'
since=$(inside 'date +%s')
inside 'quire-server site:update jane --yes 2>&1' | tee "$logs"/update.log | sed 's/^/    /'
worker_stops jane-worker-1 "$since" > "$logs"/worker-stops.log
check 'its worker, paused for the update, stops by itself: exit 0 within 5 s, not killed' "stopped_by_itself $logs/worker-stops.log"
check 'the site is updated' "grep -q 'is up to date' $logs/update.log && ! inside 'grep -A1 \"\\\"name\\\": \\\"symfony/yaml\\\"\" /srv/quire/sites/jane/composer.lock' | grep -q '\"v8.1.0\"'"
check 'it answers after its update' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
check 'the image it ran is kept to undo' "inside 'docker image inspect quire-sites/jane/php-prod:before-update' >/dev/null"
# As for an update whose migrations aren't known to have left the database alone: undoing it restores
# its backup from before
inside "docker exec -e PGPASSWORD=$postgres_password quire-server-database-1 psql -U postgres -d quire_server -qc \"UPDATE server.site_update SET migrations_ran = NULL WHERE site = 'jane' AND status = 'done'\""
# And a table the new version's migration added, with a key on the older one: undoing it leaves nothing of it
site_sql 'CREATE TABLE public.comment (post int REFERENCES public.post (id))'
since=$(inside 'date +%s')
probe
inside 'quire-server site:undo jane --yes 2>&1' | tee "$logs"/undo.log | sed 's/^/    /'
stop_probing > "$logs"/undo-probes.log
site_events jane "$since" > "$logs"/undo-events.log
sed 's/^/    /' "$logs"/undo-probes.log
check 'undoing it restores its backup with nothing of the site running' "said $logs/undo.log 'with the site stopped' && restored_offline $logs/undo-events.log jane"
check 'meanwhile visitors wait, or get "back in a moment": never an error of the site' "grep -q ' 200\$' $logs/undo-probes.log && ! grep -vqE ' (200|503)\$' $logs/undo-probes.log"
check 'undoing it puts the older version back' "grep -q 'as it was before its update' $logs/undo.log && inside 'grep -A1 \"\\\"name\\\": \\\"symfony/yaml\\\"\" /srv/quire/sites/jane/composer.lock' | grep -q '\"v8.1.0\"' && [ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
check 'what the new version added to its database is gone, and its own table is back' "[ \"\$(site_sql \"SELECT to_regclass('public.comment') IS NULL AND to_regclass('public.post') IS NOT NULL\")\" = t ]"

# A theme of the site's own, as quire:make:theme makes one, naming the Quire it was made with: Composer, in
# its container behind the gate, finds it, and an update to another release moves its line. Only planned
# (--dry-run), on files put back after: the checks below are for a site from Packagist alone.
inside 'cp -p /srv/quire/sites/jane/composer.json /root/jane-composer.json && mkdir -p /srv/quire/sites/jane/themes/own'
inside 'echo "{\"name\": \"e2e/own\", \"type\": \"quire-theme\", \"require\": {\"quire/core\": \"^0.3\"}}" > /srv/quire/sites/jane/themes/own/composer.json'
inside 'sed -i -e "s#^    \"type\": \"project\",#    \"type\": \"project\", \"repositories\": [{\"type\": \"path\", \"url\": \"themes/*\"}],#" -e "s#^        \"quire/core\":#        \"e2e/own\": \"*@dev\", \"quire/core\":#" /srv/quire/sites/jane/composer.json'
inside 'quire-server site:update jane --to=0.6.1 --dry-run 2>&1' > "$logs"/own-theme.log || true
check 'a site with a theme of its own moves to another Quire, the theme'\''s line shown' "grep -qF 'themes/own/composer.json: quire/core ^0.3 → ^0.6.1' $logs/own-theme.log && grep -q 'Nothing changed' $logs/own-theme.log # $logs/own-theme.log"
check 'and the plan leaves the theme as it is' "inside 'grep -qF \"^0.3\" /srv/quire/sites/jane/themes/own/composer.json'"
inside 'cp -p /root/jane-composer.json /srv/quire/sites/jane/composer.json && rm -r /srv/quire/sites/jane/themes/own'

# A runtime image not signed by Quire's runtime workflow (a tag that never is): nothing is built on it.
inside "sed -i '1a ARG RUNTIME=ghcr.io/quirecms/runtime:0.0-unsigned' /srv/quire/sites/jane/Dockerfile"
inside 'quire-server site:update jane --yes 2>&1' | tee "$logs"/unsigned.log | sed 's/^/    /'
check 'a runtime image that doesn'\''t check out isn'\''t built on' "grep -q 'runtime:0.0-unsigned didn.t check out' $logs/unsigned.log && grep -q 'the site is as it was before' $logs/unsigned.log && inside 'grep -A1 \"\\\"name\\\": \\\"symfony/yaml\\\"\" /srv/quire/sites/jane/composer.lock' | grep -q '\"v8.1.0\"'"
inside "sed -i '/0.0-unsigned/d' /srv/quire/sites/jane/Dockerfile"

# A broken update: the site's own code fails every request in the new version.
inside 'mkdir -p /srv/quire/sites/jane/src/EventListener && printf "%s\n" "<?php" "namespace App\\EventListener;" "use Symfony\\Component\\EventDispatcher\\Attribute\\AsEventListener;" "use Symfony\\Component\\HttpKernel\\Event\\RequestEvent;" "final class Broken { #[AsEventListener] public function __invoke(RequestEvent \$event): void { throw new \\RuntimeException(\"broken on purpose\"); } }" > /srv/quire/sites/jane/src/EventListener/Broken.php'
# Nor does it say which of Quire's migrations ran (its quire:about fails too): rolling it back restores
# its backup, as when they ran.
inside 'printf "%s\n" "<?php" "namespace App\EventListener;" "use Symfony\Component\Console\Event\ConsoleCommandEvent;" "use Symfony\Component\EventDispatcher\Attribute\AsEventListener;" "final class BrokenAbout { #[AsEventListener] public function __invoke(ConsoleCommandEvent \$event): void { if (\"quire:about\" === \$event->getCommand()?->getName()) { throw new \\RuntimeException(\"broken on purpose\"); } } }" > /srv/quire/sites/jane/src/EventListener/BrokenAbout.php'
since=$(inside 'date +%s')
inside 'quire-server site:update jane --yes 2>&1' | tee "$logs"/broken.log | sed 's/^/    /'
site_events jane "$since" > "$logs"/rollback-events.log
check 'a broken update is rolled back by itself' "grep -q 'the site is as it was before' $logs/broken.log && inside 'quire-server operations' | grep -q 'site.update.*failed'"
check 'the site answers as before' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
# Its backup is restored with nothing of the site running: the old version never ran on a database the
# new version's migrations may have changed.
check 'its backup is restored, with nothing of the site running' "inside \"quire-server operations \$(inside 'quire-server operations' | grep site.update | head -1 | awk '{print \$1}')\" | grep -q 'Restoring its backup.*with the site stopped' && restored_offline $logs/rollback-events.log jane"
check 'it is still running' "inside 'quire-server site:list' | grep jane | grep -q running"
inside 'rm -rf /srv/quire/sites/jane/src/EventListener'

echo '== Automatic updates (what the night does, run now)'
check 'a site gets security updates by default' "inside 'quire-server site:updates jane' | grep -q 'fix a known vulnerability'"
inside 'quire-server site:updates jane off >/dev/null'
# (The adopted site, in a run of every part, still gets its own: only jane's are off.)
inside 'quire-server site:update --all --automatic 2>&1' > "$logs"/automatic-off.log || true
check 'a site whose automatic updates are off gets none' "! grep -q jane $logs/automatic-off.log && grep -Eq 'No site gets automatic updates|demo' $logs/automatic-off.log"
inside 'quire-server site:updates jane security >/dev/null'
inside 'quire-server site:update --all --automatic 2>&1' | tee "$logs"/automatic.log | sed 's/^/    /'
check 'its known vulnerability is fixed by itself' "grep -Eq 'jane +updated +fixes symfony/yaml' $logs/automatic.log && ! inside 'grep -A1 \"\\\"name\\\": \\\"symfony/yaml\\\"\" /srv/quire/sites/jane/composer.lock' | grep -q '\"v8.1.0\"'"
check 'it is recorded as made by itself' "inside 'quire-server operations' | grep site.update | head -1 | grep -q 'automatic'"
check 'it answers after its automatic update' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
inside 'quire-server site:update --all --automatic 2>&1' > "$logs"/automatic-again.log
check 'the next run finds nothing to fix' "grep -Eq 'jane +up to date +no known vulnerability' $logs/automatic-again.log"
check 'Composer ran in a container of its own, gone after' "[ -z \"\$(inside 'docker ps -aq --filter label=com.quirecms.server.sandbox')\" ] && inside 'docker network inspect quire-sandbox'"
check 'that container doesn'\''t reach the database (nor the gate, which has no network)' "! inside 'docker run --rm --network quire-sandbox alpine:3.22 sh -c \"nc -zw5 quire-database 5432\"'"
# A composer.json in the site's folder that has Composer post to a plain-HTTP address (the docker-proxy's, before the gate)
inside 'cp /srv/quire/sites/jane/composer.json /root/jane-composer.json && sed -i "s#^    \"type\": \"project\",#    \"type\": \"project\", \"repositories\": [{\"type\": \"composer\", \"url\": \"http://docker-proxy:2375\", \"options\": {\"http\": {\"method\": \"POST\"}}}], \"config\": {\"secure-http\": false},#" /srv/quire/sites/jane/composer.json'
check 'a composer.json fetching other than over HTTPS is refused' "inside 'quire-server site:audit jane 2>&1' | tr -s ' \\n' ' ' | grep -q 'over HTTPS only' && inside 'quire-server site:update jane --dry-run 2>&1' | tr -s ' \\n' ' ' | grep -q 'over HTTPS only'"
inside 'cp /root/jane-composer.json /srv/quire/sites/jane/composer.json'

echo '== A site'\''s packages (site:packages)'
lock=/srv/quire/sites/jane/composer.lock
# A package's version in the site's lock, and how many packages it has
locked() { inside "grep -A1 '\"name\": \"$1\"' $lock" | sed -n 's/.*"version": "\(.*\)".*/\1/p'; }
count() { inside "grep -c '^            \"name\": ' $lock"; }
yaml_before=$(locked symfony/yaml)
packages_before=$(count)
inside 'quire-server site:packages jane 2>&1' > "$logs"/packages.log || true
check 'it lists what the site came with' "grep -Eq 'quire/core .*with the site' $logs/packages.log"
check 'a package that isn'\''t Quire'\''s is added only with --third-party' "inside 'quire-server site:packages jane add psr/simple-cache --yes 2>&1' | tr -s ' \\n' ' ' | grep -q 'with --third-party'"
check 'only Quire extensions and themes are added (Packagist says psr/simple-cache is a library)' "inside 'quire-server site:packages jane add psr/simple-cache --third-party --yes 2>&1' | tr -s ' \\n' ' ' | grep -q 'not a Quire extension or theme' && ! inside 'grep -q psr/simple-cache /srv/quire/sites/jane/composer.json'"
inside 'quire-server site:packages jane add quire/analytics --dry-run 2>&1' > "$logs"/packages-plan.log || true
check 'the plan shows what it adds, and where from, and changes nothing' "grep -q 'New quire/analytics' $logs/packages-plan.log && grep -q 'New quire/privacy' $logs/packages-plan.log && grep -q 'Nothing changed' $logs/packages-plan.log && [ -z \"\$(locked quire/analytics)\" ]"
inside 'quire-server site:packages jane add quire/analytics --yes 2>&1' | tee "$logs"/packages-add.log | sed 's/^/    /'
check 'Quire'\''s analytics is added: installed, not enabled' "grep -q 'installed, not enabled' $logs/packages-add.log && [ -n \"\$(locked quire/analytics)\" ] && inside 'docker exec jane-php-1 bin/console quire:about --format=json' | grep -A3 '\"package\": \"quire/analytics\"' | grep -q '\"status\": \"disabled\"'"
# The newest release on Packagist, which site:packages took: a later update moves back to it
newest=$(locked quire/analytics)
check 'Packagist has a release of it newer than the 0.3.0 the site is moved back to' "[ -n '$newest' ] && [ '$newest' != v0.3.0 ]"
check 'nothing else moved: it and what it needs (quire/privacy), no more' "[ \"\$(count)\" = \$((packages_before + 2)) ] && [ \"\$(locked symfony/yaml)\" = '$yaml_before' ]"
check 'it is recorded with the site'\''s composer.json, and logged' "inside 'grep -A2 \"\\\"quire-server\\\"\" /srv/quire/sites/jane/composer.json' | grep -q 'quire/analytics' && inside 'quire-server operations' | grep site.packages | head -1 | grep -q succeeded"
check 'it answers after its package is added' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
inside 'docker exec jane-php-1 bin/console quire:extension:enable quire-analytics --no-interaction' > "$logs"/packages-enable.log 2>&1 || sed 's/^/    /' "$logs"/packages-enable.log
check 'it isn'\''t removed while the site runs it' "inside 'quire-server site:packages jane remove quire/analytics --yes 2>&1' | tr -s ' \\n' ' ' | grep -q 'runs quire/analytics' && [ -n \"\$(locked quire/analytics)\" ]"
inside 'docker exec jane-php-1 bin/console quire:extension:disable quire-analytics --no-interaction' > /dev/null 2>&1 || true
check 'nor while it runs what would go with it' "inside 'quire-server site:packages jane remove quire/analytics --yes 2>&1' | tr -s ' \\n' ' ' | grep -q 'runs quire/privacy' && [ -n \"\$(locked quire/analytics)\" ]"
inside 'docker exec jane-php-1 bin/console quire:extension:disable quire-privacy --no-interaction' > /dev/null 2>&1 || true

# Third-party packages held, with Packagist's real releases: the record says quire/analytics is a third party's (as an
# added acme/reviews would be), and the site runs its older 0.3.0. No update moves it, automatic or not.
inside "sed -i 's/\"third-party\": false/\"third-party\": true/' /srv/quire/sites/jane/composer.json"
# Its constraint widened, as an owner's "acme/reviews:^0.3" would be (site:packages added it as ^0.3.1),
# then the older release, with Composer in the machine, as the site's owner (the agent has none)
inside "sed -i 's#\"quire/analytics\": \"[^\"]*\"#\"quire/analytics\": \"^0.3\"#' /srv/quire/sites/jane/composer.json"
inside "docker run --rm --user \$(stat -c %u:%g $lock) -e COMPOSER_HOME=/tmp/composer -v /srv/quire/sites/jane:/srv/quire/sites/jane -w /srv/quire/sites/jane composer:2.10.3 update quire/analytics --with=quire/analytics:0.3.0 --no-install --no-scripts --no-plugins --ignore-platform-reqs --no-interaction --no-progress" 2>&1 | sed 's/^/    /'
check 'the site has the older release of a "third party'\''s" package' "[ \"\$(locked quire/analytics)\" = v0.3.0 ]"
inside 'quire-server site:update jane --dry-run 2>&1' > "$logs"/packages-held.log || true
check 'an update holds it where it is, and says how it moves' "grep -q 'Held.*quire/analytics v0.3.0' $logs/packages-held.log && ! grep -Eq \"^ *quire/analytics +v0.3.0 +$newest\" $logs/packages-held.log"
inside 'quire-server site:updates jane all >/dev/null'
inside 'quire-server site:update --all --automatic 2>&1' > "$logs"/packages-automatic.log || true
check 'nor does the night'\''s, everything allowed' "grep -q jane $logs/packages-automatic.log && [ \"\$(locked quire/analytics)\" = v0.3.0 ]"
inside 'quire-server site:updates jane security >/dev/null'
check 'moving it asks for --third-party again' "inside 'quire-server site:packages jane update quire/analytics --yes 2>&1' | tr -s ' \\n' ' ' | grep -q 'with --third-party' && [ \"\$(locked quire/analytics)\" = v0.3.0 ]"
inside 'quire-server site:packages jane update quire/analytics --third-party --yes 2>&1' | tee "$logs"/packages-update.log | sed 's/^/    /'
check 'only "site:packages … update" moves it' "grep -q 'runs quire/analytics $newest' $logs/packages-update.log && [ \"\$(locked quire/analytics)\" = $newest ] && [ \"\$(locked symfony/yaml)\" = '$yaml_before' ]"

inside 'quire-server site:packages jane remove quire/analytics --yes 2>&1' | tee "$logs"/packages-remove.log | sed 's/^/    /'
check 'once the site runs neither, it is removed with what only it needed' "grep -q 'have quire/analytics any more' $logs/packages-remove.log && [ -z \"\$(locked quire/analytics)\" ] && [ -z \"\$(locked quire/privacy)\" ] && [ \"\$(count)\" = $packages_before ] && ! inside 'grep -q quire-server /srv/quire/sites/jane/composer.json'"
check 'it answers after its package is removed' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
check 'what the site came with isn'\''t removed here' "inside 'quire-server site:packages jane remove quire/theme-default --yes 2>&1' | tr -s ' \\n' ' ' | grep -q 'came with the site'"
fi

if want git; then
echo '== A site in Git mode (a repository on an SSH Git server, deployed from it)'
# A Git server only the agent's network reaches, accepting nothing but the keys added to it.
inside 'docker run -d --name git-server --network quire-data --network-alias git.e2e.test alpine:3.22 sh -c "apk add -q --no-cache openssh git && ssh-keygen -A && adduser -D -s /usr/bin/git-shell git && sed -i \"s/^git:!:/git:*:/\" /etc/shadow && mkdir -p /home/git/.ssh && touch /home/git/.ssh/authorized_keys && chown -R git:git /home/git && chmod 700 /home/git/.ssh && exec /usr/sbin/sshd -D -e" >/dev/null'
skeleton /root/blog/w /root/blog
until inside 'docker exec git-server sh -c "id git && pgrep sshd"' >/dev/null 2>&1; do sleep 2; done
commit() { inside "docker exec git-server sh -c 'cd /tmp/w && $1 && git add -A && git -c user.email=dev@example.com -c user.name=Dev commit -qm \"$2\" && git push -q /home/git/blog.git main && chown -R git:git /home/git/blog.git'"; }
inside 'tar -C /root/blog/w -cf - . | docker exec -i git-server sh -c "mkdir -p /tmp/w && tar -C /tmp/w -xf - && cd /tmp/w && git init -q -b main && git init -q --bare -b main /home/git/blog.git && git config --global --add safe.directory /home/git/blog.git"'
commit 'true' 'The site'
key=$(inside 'quire-server site:key blog' | grep '^ssh-ed25519 ')
inside "docker exec git-server sh -c 'echo \"$key\" >> /home/git/.ssh/authorized_keys'"
check 'its deploy key is root'\''s only, outside its folder' "[ \"\$(inside 'stat -c %a /srv/quire/server/keys/blog /srv/quire/server/keys/blog/id_ed25519' | tr '\n' ' ')\" = '700 600 ' ]"
check 'a repository on one of this machine'\''s own names is refused' "inside 'quire-server site:add blog --git=ssh://git@git-server/home/git/blog.git --branch=main --domain=blog.test --admin-email=dev@example.com 2>&1' | tr -s ' \n' ' ' | grep -q 'on a host on the internet'"
# git.e2e.test is on one of the machine's own networks, as a public name could be made to point
check 'a name on a private address is refused, saying how to allow one' "inside 'quire-server site:add blog --git=ssh://git@git.e2e.test/home/git/blog.git --branch=main --domain=blog.test --admin-email=dev@example.com 2>&1' | tr -s ' \n' ' ' | grep -q 'QUIRE_SERVER_GIT_PRIVATE_HOSTS' && ! inside 'test -e /srv/quire/sites/blog'"
# The owner's own Git server, allowed by name
inside "printf 'QUIRE_SERVER_GIT_PRIVATE_HOSTS=git.e2e.test\\n' >> /srv/quire/server/server.env && quire-server up >/dev/null 2>&1"
inside 'quire-server site:add blog --git=ssh://git@git.e2e.test/home/git/blog.git --branch=main --domain=blog.test --admin-email=dev@example.com 2>&1' | tee "$logs"/git-add.log | sed 's/^/    /'
gresolve='--resolve blog.test:443:127.0.0.1'
check 'it runs its repository'\''s branch' "[ \"\$(inside \"curl -sk $gresolve -o /dev/null -w '%{http_code}' https://blog.test/\")\" = 200 ]"
check 'its checkout is clean (the server'\''s files excluded)' "[ -z \"\$(inside 'git -C /srv/quire/sites/blog status --porcelain')\" ] && inside 'test -f /srv/quire/sites/blog/prod.env'"
check 'no key in its folder or its image' "! inside 'grep -rl \"PRIVATE KEY\" /srv/quire/sites/blog' && ! inside 'docker exec blog-php-1 grep -rl \"PRIVATE KEY\" /app'"
commit 'mkdir -p public && echo two > public/hello.txt' 'Two'
inside 'quire-server site:deploy blog 2>&1' | sed 's/^/    /'
check 'a deploy runs the new commit' "[ \"\$(inside \"curl -sk $gresolve https://blog.test/hello.txt\")\" = two ]"
# A commit whose Compose file asks for one of the server's settings (Compose fills in "${…}" from the
# environment it runs in before the site's env file)
inside "printf '%s\n' '{print} /^    environment:\$/ && !done {print \"      QUIRE_LEAK: \${QUIRE_SERVER_POSTGRES_ADMIN_URL:-none}\"; done = 1}' > /root/leak.awk && docker cp /root/leak.awk git-server:/tmp/leak.awk"
commit 'awk -f /tmp/leak.awk compose.prod.yaml > /tmp/c && cat /tmp/c > compose.prod.yaml' 'Settings'
inside 'quire-server site:deploy blog 2>&1' | sed 's/^/    /'
check 'a site'\''s Compose file gets none of the server'\''s settings' "[ \"\$(inside 'docker exec blog-php-1 printenv QUIRE_LEAK')\" = none ]"
check 'it runs with its own APP_SECRET, not the agent'\''s' "s=\$(inside 'docker exec blog-php-1 printenv APP_SECRET') && [ -n \"\$s\" ] && inside \"grep -qxF \\\"APP_SECRET='\$s'\\\" /srv/quire/sites/blog/prod.env\" && [ \"\$s\" != \"\$(inside 'docker exec quire-server-agent-1 printenv APP_SECRET')\" ]"
# Commits reading files outside the site (another site's prod.env could be named), then its own server files
commit 'printf "include:\n  - path: compose.yaml\n    env_file: ../../server/server.env\n" >> compose.prod.yaml' 'Include'
inside 'quire-server site:deploy blog 2>&1' | tee "$logs"/git-include.log | sed 's/^/    /'
check 'a commit including other files is refused, never read' "grep -q '\"include\" reads other files' $logs/git-include.log && grep -q 'as it was before' $logs/git-include.log"
commit 'git revert --no-commit HEAD' 'Back'
commit 'printf "services: {}\n" > compose.server.yaml' 'Its own server file'
inside 'quire-server site:deploy blog 2>&1' | tee "$logs"/git-tracked.log | sed 's/^/    /'
check 'a commit with the server'\''s own files is refused, they stay' "grep -q 'the server.s own files' $logs/git-tracked.log && inside 'grep -q cap_drop /srv/quire/sites/blog/compose.server.yaml'"
commit 'git revert --no-commit HEAD' 'Back again'
check 'its image is named in its own namespace' "image_names blog-php-1 | grep -q 'quire-sites/blog/php-prod:'"
# A commit building an image under another site's name (its next start would run this code)
inside "printf '%s\n' '{print} /^services:\$/ && !done {print \"  squat:\"; print \"    build: .\"; print \"    image: quire-sites/jane/php-prod\"; done = 1}' > /root/squat.awk && docker cp /root/squat.awk git-server:/tmp/squat.awk"
commit 'awk -f /tmp/squat.awk compose.prod.yaml > /tmp/c && cat /tmp/c > compose.prod.yaml' 'Squat'
# jane's image as it is (none, unless the sites part made jane in this run)
jane_image() { inside 'docker image inspect --format "{{.Id}}" quire-sites/jane/php-prod 2>/dev/null' || true; }
jane_before=$(jane_image)
inside 'quire-server site:deploy blog 2>&1' | tee "$logs"/git-squat.log | sed 's/^/    /'
check 'a commit naming another site'\''s image is refused, never built' "grep -q 'quire-sites/jane/php-prod' $logs/git-squat.log && grep -q 'as it was before' $logs/git-squat.log && [ \"\$(jane_image)\" = '$jane_before' ]"
commit 'git revert --no-commit HEAD' 'Back'
# A commit adding a service with Docker's defaults (NET_RAW) in the web container's network
inside "printf '%s\n' '{print} /^services:\$/ && !done {print \"  sidecar:\"; print \"    image: alpine:3.22\"; print \"    network_mode: service:php\"; done = 1}' > /root/sidecar.awk && docker cp /root/sidecar.awk git-server:/tmp/sidecar.awk"
commit 'awk -f /tmp/sidecar.awk compose.prod.yaml > /tmp/c && cat /tmp/c > compose.prod.yaml' 'Sidecar'
inside 'quire-server site:deploy blog 2>&1' | tee "$logs"/git-sidecar.log | sed 's/^/    /'
check 'a commit adding a service with Docker'\''s defaults is refused, never started' "tr -s ' \\n' ' ' < $logs/git-sidecar.log | grep -q 'cap_drop: \[ALL\]. is missing' && ! inside 'docker ps -a --format \"{{.Names}}\"' | grep -q '^blog-sidecar'"
commit 'git revert --no-commit HEAD' 'Back again'
inside "printf '\nQUIRE_SERVER_GIT_POLL_SECONDS=60\n' >> /srv/quire/server/server.env && quire-server up >/dev/null 2>&1 && quire-server site:poll blog on >/dev/null"
commit 'echo three > public/hello.txt' 'Three'
waited=0
# Until the agent's deploy has finished (not just the new version answering: it's checked and recorded after).
until inside 'quire-server operations --site=blog' | grep 'site.deploy' | head -1 | grep -q 'polling.*succeeded' || [ $waited -ge 420 ]; do sleep 15; waited=$((waited + 15)); done
check 'the agent deploys a new commit by itself' "[ \"\$(inside \"curl -sk $gresolve https://blog.test/hello.txt\")\" = three ] && inside 'quire-server operations --site=blog' | grep 'site.deploy' | grep -q polling"
inside 'quire-server site:poll blog off >/dev/null'
inside 'quire-server site:undo blog --yes 2>&1' | sed 's/^/    /'
check 'undoing a deploy runs the commit before' "[ \"\$(inside \"curl -sk $gresolve https://blog.test/hello.txt\")\" = two ]"
commit 'ln -sf /srv/quire/server/keys/blog/id_ed25519 public/key.txt' 'A link to its own key'
inside 'quire-server site:deploy blog 2>&1' | sed 's/^/    /'
check 'a symbolic link in the repository is a plain file, not the key' "inside \"curl -sk $gresolve https://blog.test/key.txt\" | grep -q '^/srv/quire/server/keys/blog/id_ed25519' && ! inside \"curl -sk $gresolve https://blog.test/key.txt\" | grep -q 'PRIVATE KEY'"
# A commit adding a service on the docker-proxy's network (which is root on the host)
inside "printf '%s\n' '{print} /^services:\$/ && !done {print \"  proxied:\"; print \"    image: alpine:3.22\"; print \"    network_mode: quire-docker\"; done = 1}' > /root/network.awk && docker cp /root/network.awk git-server:/tmp/network.awk"
commit 'awk -f /tmp/network.awk compose.prod.yaml > /tmp/c && cat /tmp/c > compose.prod.yaml' 'Network'
inside 'quire-server site:deploy blog 2>&1' | tee "$logs"/git-network.log | sed 's/^/    /'
check 'a commit joining another network is refused, never started' "grep -q 'network_mode: quire-docker' $logs/git-network.log && grep -q 'as it was before' $logs/git-network.log && ! inside 'docker ps -a --format \"{{.Names}}\"' | grep -q '^blog-proxied'"
# A commit giving the site's web container every privilege
inside "printf '%s\n' '{print} /^  php:\$/ && !done {print \"    privileged: true\"; done = 1}' > /root/privileged.awk && docker cp /root/privileged.awk git-server:/tmp/privileged.awk"
commit 'awk -f /tmp/privileged.awk compose.prod.yaml > /tmp/c && cat /tmp/c > compose.prod.yaml' 'Privileged'
inside 'quire-server site:deploy blog 2>&1' | tee "$logs"/git-hostile.log | sed 's/^/    /'
check 'a commit asking for privileges is refused, never built' "grep -q 'privileged' $logs/git-hostile.log && grep -q 'as it was before' $logs/git-hostile.log && [ \"\$(inside 'docker inspect blog-php-1 --format \"{{.HostConfig.Privileged}}\"')\" = false ] && [ \"\$(inside \"curl -sk $gresolve -o /dev/null -w '%{http_code}' https://blog.test/key.txt\")\" = 200 ]"
check 'updates of a Git mode site are made in its repository' "inside 'quire-server site:update blog --yes 2>&1' | grep -q 'follows a Git repository'"
inside 'quire-server site:remove blog --yes 2>&1' | sed 's/^/    /'
check 'removing it deletes its deploy key' "! inside 'test -e /srv/quire/server/keys/blog'"
fi

if [ "${KEEP:-}" = 1 ]; then echo "$failures check(s) failed so far; the site is kept."; exit 0; fi

if want sites; then
# When the front door started, and how often Docker started it again: logged around the steps after
# which it was once found started again (what starts it isn't known yet)
front_starts() { echo "$1: $(inside "docker inspect -f '{{.RestartCount}} {{.State.StartedAt}}' quire-server-front-1")" >> "$logs"/front-starts.log; }
front_starts 'before the crash cut short'
echo '== A release a crash cut short, put back at the agent'\''s start'
# As a power cut in the middle of a rebuild leaves it: its intent, naming the image it ran before (the
# one kept to undo its update, which differs from the one it runs now)
before=$(inside "docker image inspect quire-sites/jane/php-prod:before-update jane-php-prod:before-update --format '{{.Id}}' 2>/dev/null" | head -1)
# The image's name, as the server writes it in an intent (SiteFiles::image): not Config.Image, an ID since 0.3
intent_image=quire-sites/jane/php-prod
inside "printf '{\"operation\": \"x\", \"what\": \"rebuild\", \"image\": \"%s\", \"image_before\": \"%s\", \"backup\": null, \"put_back\": []}\n' '$intent_image' '$before' > /srv/quire/backups/jane/release.json && chmod 600 /srv/quire/backups/jane/release.json"
inside 'docker restart quire-server-agent-1 >/dev/null'
waited=0
until inside 'quire-server operations --site=jane' | grep site.recover | grep -qv running || [ $waited -ge 300 ]; do sleep 10; waited=$((waited + 10)); done
check 'the agent puts the site back as it was before, by itself' "inside 'quire-server operations --site=jane' | grep -q 'site.recover.*succeeded' && [ \"\$(inside \"docker inspect jane-php-1 --format '{{.Image}}'\")\" = \"$before\" ] && ! inside 'test -e /srv/quire/backups/jane/release.json' && [ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"

front_starts 'after the agent started again'
echo '== Its domains change'
inside 'quire-server site:domains jane --domain=jane.test --domain=www.jane.test --domain=jane2.test --yes 2>&1' | sed 's/^/    /'
check 'a domain it gets is served' "[ \"\$(inside \"curl -sk --resolve jane2.test:443:127.0.0.1 -o /dev/null -w '%{http_code}' https://jane2.test/\")\" = 200 ] && [ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
check 'one it no longer has is not (421)' "[ \"\$(inside \"curl -sk --resolve jane.127.0.0.1.sslip.io:443:127.0.0.1 -o /dev/null -w '%{http_code}' https://jane.127.0.0.1.sslip.io/\")\" = 421 ]"
check 'they are listed, the main one first' "inside 'quire-server site:domains jane' | head -1 | grep -qx 'jane.test (main)'"
inside 'quire-server site:domains jane --domain=jane.test --domain=www.jane.test --domain=jane.127.0.0.1.sslip.io --yes >/dev/null 2>&1'
check 'the front door still reads the host'\''s files' front_files_match

front_starts 'after the domains changed'
echo '== A release file edited by hand: status says so, until it is put back'
# Edited and put back in place, as an editor that writes into the file does. (A file written anew
# while a container keeps the old one: the gate's case below.) The front door made again first,
# so it reads the host's file itself, not the old one the update above left it on.
inside 'quire-server up --force-recreate front >/dev/null 2>&1'
inside 'cp -p /srv/quire/server/front/Caddyfile /root/Caddyfile.release && echo "# edited by hand" >> /srv/quire/server/front/Caddyfile'
check 'the front door reads the edit' front_reads_edit
inside 'quire-server status 2>&1' > "$logs"/status-edited.log || true
check 'status names the file and how to put it back' "grep -q 'files differ from its release.s: front/Caddyfile' $logs/status-edited.log && grep -q 'Put it back as the checkout it was installed from has it' $logs/status-edited.log # $logs/status-edited.log"
inside 'cat /root/Caddyfile.release > /srv/quire/server/front/Caddyfile'
check 'put back, the front door reads it, and status finds nothing' 'front_files_match && no_drift'

front_starts 'after the front door'\''s file was put back'
sed 's/^/    front door: /' "$logs"/front-starts.log
echo '== The gate'\''s settings edited by hand: the same, until the gate is made again'
# A comment only: the policy it enforces stays the same, whichever copy it reads
inside 'cp -p /srv/quire/server/gate/yorvogate.yaml /root/yorvogate.release && echo "# edited by hand" >> /srv/quire/server/gate/yorvogate.yaml'
check 'the gate reads the edited file (the same inode), and status names the file' "gate_files_match && inside 'quire-server status 2>&1' | grep -q 'files differ from its release.s: gate/yorvogate.yaml'"
inside 'rm /srv/quire/server/gate/yorvogate.yaml && cp -p /root/yorvogate.release /srv/quire/server/gate/yorvogate.yaml'
check 'put back, the gate still reads the edited file' '! gate_files_match'
inside 'quire-server status 2>&1' > "$logs"/status-gate-stale.log || true
check 'status says so, and how to make it again' "grep -q 'The Docker gate runs with other files than the server.s' $logs/status-gate-stale.log && grep -q 'quire-server up --force-recreate gate' $logs/status-gate-stale.log && ! grep -q 'differ from its release' $logs/status-gate-stale.log # $logs/status-gate-stale.log"
inside 'quire-server up --force-recreate gate' > "$logs"/up-gate.log 2>&1 || true
check 'made again, it reads the release'\''s settings, status finds nothing, and jane is served' "gate_files_match && no_drift && inside \"curl -sk $resolve https://jane.test/\" | grep -q Jane && inside 'quire-server site:console jane quire:about 2>&1' | grep -q Quire # $logs/up-gate.log"

echo '== The owner'\''s commands: the server'\''s settings, a site'\''s mail and its own commands, without root'\''s editor'
postgres_secret=$(inside "sed -n 's/^QUIRE_SERVER_POSTGRES_PASSWORD=//p' /srv/quire/server/server.env" | tr -d "'")
mailer_before=$(inside "sed -n 's/^QUIRE_SERVER_MAILER_DSN=//p' /srv/quire/server/server.env" | tr -d "'")
jane_mailer_before=$(inside "sed -n 's/^MAILER_DSN=//p' /srv/quire/sites/jane/prod.env" | tr -d "'")
check '"settings" shows them, never a secret' "inside 'quire-server settings 2>&1' | grep -q 'QUIRE_SERVER_POSTGRES_PASSWORD.*set (not shown)' && ! inside 'quire-server settings 2>&1' | grep -qF '$postgres_secret'"
inside 'quire-server settings:set NAME=e2e-server QUIRE_VERSION=^0.2 2>&1' > "$logs"/settings-set.log || true
check '"settings:set" changes them, and the server runs with them' "grep -q 'OK. Changed QUIRE_SERVER_NAME, QUIRE_SERVER_QUIRE_VERSION' $logs/settings-set.log && inside 'grep -qx QUIRE_SERVER_NAME=.e2e-server. /srv/quire/server/server.env' && [ \"\$(inside \"docker inspect quire-server-agent-1 --format '{{.State.Health.Status}}'\")\" = healthy ] # $logs/settings-set.log"
check 'a secret on the command line is refused' "! inside 'quire-server settings:set MAILER_DSN=smtp://u:p@mail.test:25 2>&1' && ! inside 'grep -q mail.test /srv/quire/server/server.env'"
inside "printf '%s\\n' 'smtp://e2e:hunter22@mail.test:25' | quire-server settings:set MAILER_DSN 2>&1" > "$logs"/settings-secret.log || true
check 'a secret from standard input is taken, and shown without its password' "inside 'grep -q mail.test /srv/quire/server/server.env' && inside 'quire-server settings 2>&1' | grep -qF 'smtp://e2e:(password)@mail.test:25' && ! inside 'quire-server settings 2>&1' | grep -q hunter22 # $logs/settings-secret.log"
check 'its changes are in the operation log, without values' "inside 'quire-server operations' | grep -q 'server.settings' && ! inside \"quire-server operations \$(inside 'quire-server operations' | grep -m1 server.settings | awk '{print \$1}') 2>&1\" | grep -q hunter22"
inside 'quire-server site:mail jane --server 2>&1' > "$logs"/site-mail.log || true
check '"site:mail --server" gives a site the server'\''s mailer, and it runs with it' "inside 'grep -q \"^MAILER_DSN=.smtp://e2e:hunter22@mail.test:25\" /srv/quire/sites/jane/prod.env' && inside 'quire-server site:mail jane' | grep -qF 'smtp://e2e:(password)@mail.test:25' && [ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ] # $logs/site-mail.log"
check '"site:console" runs one of the site'\''s commands' "inside 'quire-server site:console jane quire:user:list 2>&1' | grep -q jane@example.com"
check 'a deploy key is named after the server and the site' "inside 'quire-server site:key e2e-key 2>&1' | grep -q 'ssh-ed25519 .* e2e-server:e2e-key\$'"
# As they were, for what follows
if [ -n "$jane_mailer_before" ]; then inside "printf '%s\\n' '$jane_mailer_before' | quire-server site:mail jane --set >/dev/null 2>&1" || true; else inside 'quire-server site:mail jane --none >/dev/null 2>&1' || true; fi
inside "printf '%s\\n' '$mailer_before' | quire-server settings:set MAILER_DSN >/dev/null 2>&1" || true

echo '== The machine restarts: everything comes back by itself'
# As a reboot does it: Docker stops every container and starts again with the data it had. A container
# Docker counts as stopped by hand (any docker stop, or docker kill with any signal, since it last
# started) stays down; the server's PostgreSQL did, after the agent reloaded its rules with a kill.
docker restart "$dind" >/dev/null
until inside 'docker info' >/dev/null 2>&1; do sleep 1; done
# All three, not only the site: it can answer before the health checks of PostgreSQL and the agent
# have run once (they're "starting" until then)
back="inside 'quire-server ps --format \"{{.Service}} {{.Health}}\"' | grep -q 'database healthy' && inside 'quire-server ps --format \"{{.Service}} {{.Health}}\"' | grep -q 'agent healthy' && [ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 200 ]"
waited=0
until eval "$back" >/dev/null 2>&1 || [ $waited -ge 300 ]; do sleep 5; waited=$((waited + 5)); done
check 'after the machine restarts, the server'\''s PostgreSQL, its agent and the site come back by themselves' "$back"

echo '== Removing the site'
inside 'quire-server site:remove jane --yes 2>&1' | tee "$logs"/remove.log | sed 's/^/    /'
check 'it says how to bring it back' "grep -q 'site:restore-removed jane' $logs/remove.log"
check 'its final backup is kept' "inside 'ls /srv/quire/backups/jane/final-*.tar'"
check 'its folder is archived, not deleted' "inside 'ls -d /srv/quire/sites/.removed/jane-*'"
# (Caddy keeps a certificate it already has in its cache: the handshake may still succeed, but nothing is served.)
check 'it is no longer served (421)' "[ \"\$(inside \"curl -sk $resolve -o /dev/null -w '%{http_code}' https://jane.test/\")\" = 421 ]"
check 'its containers are gone' "! inside 'docker ps -a --format \"{{.Names}}\"' | grep -q '^jane-'"
check 'its database is gone' "pg \"SELECT count(*) FROM pg_database WHERE datname = 'site_jane'\" | grep -qx 0"
check 'the front door still reads the host'\''s files' front_files_match

echo '== A way back: a removed site brought back, a restore undone'
inside 'quire-server site:restore-removed jane --yes 2>&1' | tee "$logs"/restore-removed.log | sed 's/^/    /'
check 'a removed site comes back, with its data and its domains' "grep -q 'runs again' $logs/restore-removed.log && inside 'quire-server site:list' | grep -q 'jane .*running' && inside 'quire-server site:list' | grep -q www.jane.test && inside \"curl -sk $resolve https://jane.test/\" | grep -q Jane"
final=$(inside 'ls /srv/quire/backups/jane/' | grep -m1 '^final-.*\.tar$')
check 'its backups on the server are listed' "inside 'quire-server backups jane --local' | grep -q '$final'"
inside "quire-server backups:restore jane --file=$final --yes 2>&1" | tee "$logs"/restore-file.log | sed 's/^/    /'
check 'one of them restores it, and says how to undo that' "grep -q 'is as $final has it' $logs/restore-file.log && grep -q 'backups:restore jane --file=before-restore-' $logs/restore-file.log && inside \"curl -sk $resolve https://jane.test/\" | grep -q Jane"
check 'another site'\''s, or a path elsewhere, is refused' "inside 'quire-server backups:restore jane --file=../demo/x.tar --yes 2>&1' | grep -q 'isn.t one of'"
inside 'quire-server site:remove jane --yes >/dev/null 2>&1'

fi

if rollingback; then
from=${E2E_ROLLBACK_FROM:-0.5.2}
to=${E2E_ROLLBACK_TO:-0.6.1}
# The gate a release on the machine pins (its compose.yaml), by its digest
machine_gate() { inside "grep -o 'ghcr.io/yorvolabs/yorvogate:[^ ]*' /srv/quire/server/compose.yaml | head -1"; }
# The gate's log lines about its state file (JSON, one a line): "state file" at a level, with its reason
state_said() { grep '"msg":"state file"' "$1"; }
# Exactly one, at that level, saying that
state_said_once() { [ "$(state_said "$1" | wc -l)" -eq 1 ] && state_said "$1" | grep -q "\"level\":\"$2\"" && state_said "$1" | grep -q "$3"; }
echo "== Quire Server $from with two sites"
for site in jane kim; do
	inside "quire-server site:add $site --domain=$site.test --admin-email=$site@example.com --title=\"Site $site\" 2>&1" > "$logs/add-$site.log" || sed 's/^/    /' "$logs/add-$site.log"
done
served() { inside "curl -sk --resolve $1.test:443:127.0.0.1 https://$1.test/" | grep -q "Site $1"; }
check "both run and are served on $from" 'served jane && served kim'
# A container's names on a network
names() { inside "docker inspect $1 --format '{{range \$name, \$n := .NetworkSettings.Networks}}{{\$name}}:{{join \$n.DNSNames \",\"}} {{end}}'"; }
# The agent's start, done: it says so when it starts its rounds
started() { inside 'for i in $(seq 180); do quire-server logs agent 2>&1 | grep -q "Automatic updates" && exit 0; sleep 2; done; exit 1'; }
# What a rollback puts back: the release's files and server.env as they were, as ServerFolder::archive
# and restore do. What's kept from one release to the next (ServerFolder::KEPT: the front door's
# domains, keys, …) stays where it is: the running front door mounts its domains folder.
release_entries="find . -mindepth 1 -maxdepth 1 ! -name server.env ! -name 'server.env.*' ! -name '.update-*' ! -name domains ! -name keys ! -name .updater-key ! -name signing ! -name work"
archive() { inside "cd /srv/quire/server && { $release_entries; echo ./server.env; } | tar -cf /root/server-before.tar -T -"; }
put_back() { inside "cd /srv/quire/server && $release_entries -exec rm -rf {} + && tar -xf /root/server-before.tar --no-same-owner"; }
archive
# This checkout's files and agent, as an update replaces them
# (and its record of the release's files' checksums, as ServerFolder writes it: what's kept left out)
move_here() { inside 'tar -C /root/quire-server -cf - . | tar -C /srv/quire/server -xf - --no-same-owner' && inside "sed -i 's/^QUIRE_SERVER_IMAGE=.*/QUIRE_SERVER_IMAGE=/' /srv/quire/server/server.env" && inside 'cd /srv/quire/server && find . -type f ! -name .installed-files ! -name .installed ! -name "server.env*" ! -name .updater-key ! -path "./domains/*" ! -path "./keys/*" ! -path "./signing/*" ! -path "./work/*" ! -path "./.update-*" -print0 | xargs -0 sha256sum | LC_ALL=C sort > .installed-files && chmod 600 .installed-files'; }

# An update to this release from $from: its updater writes the update's record, puts the release's files
# in place and starts them as ServerStack::up does. This release's first step refuses it before any of
# its containers starts, and the updater puts the files back.
echo "== $from updated to this checkout: refused before anything of it starts, then put back"
inside "mkdir -p /srv/quire/backups/server && printf '{\"from\":\"%s\",\"to\":\"dev\"}\n' $from > /srv/quire/backups/server/swap.json && chmod 600 /srv/quire/backups/server/swap.json"
move_here
inside 'cd /srv/quire/server && docker compose --env-file server.env up --detach --no-build --remove-orphans --wait --wait-timeout 300 2>&1' > "$logs"/up-floor.log || true
sed 's/^/    /' "$logs"/up-floor.log | tail -4
inside 'docker logs quire-server-update-from-0.6-or-later-1 2>&1' > "$logs"/floor.log || true
sed 's/^/    /' "$logs"/floor.log
check 'the start stops at its first step, which the updater shows by name' "said $logs/up-floor.log 'update-from-0.6-or-later\" didn.t complete successfully: exit 1' # $logs/up-floor.log"
check 'the step says why, and what to do' "said $logs/floor.log \"this one runs $from. Update it to 0.6.1 first\" # $logs/floor.log"
# This checkout's gate, by its digest (compose.yaml): not the one $from runs
this_gate=$(grep -o 'ghcr.io/yorvolabs/yorvogate:[^ ]*' "$here"/compose.yaml | head -1)
check 'nothing of this release runs: not its gate, not its agent (this checkout'\''s image)' "! inside \"docker ps --format '{{.Image}}'\" | grep -qF '$this_gate' && ! inside \"docker ps --format '{{.Image}}'\" | grep -Eq '^quire-server-agent(:latest)?\\$'"
put_back
inside 'rm /srv/quire/backups/server/swap.json'
inside 'quire-server up 2>&1' > "$logs"/up-back-floor.log || sed 's/^/    /' "$logs"/up-back-floor.log
started || true
check "it runs $from again, both sites served" "inside 'quire-server version' | grep -q \"^Quire Server $from\" && served jane && served kim"

# The way a server on $from comes to this release: first to $to, with $from's own updater (a published
# release, its signatures checked)
echo "== $from updates itself to Quire Server $to"
inside "quire-server update --to=$to --yes 2>&1" > "$logs"/update-real.log || true
sed 's/^/    /' "$logs"/update-real.log | tail -6
started || true
to_gate=$(machine_gate)
check "it runs Quire Server $to, its gate ${to_gate#ghcr.io/yorvolabs/}" "inside 'quire-server version' | grep -q \"^Quire Server $to\\\$\" && inside \"docker inspect quire-server-gate-1 --format '{{.Config.Image}}'\" | grep -qF '$to_gate'"
check 'jane and kim are served' 'served jane && served kim'
archive

echo '== It moves to this checkout, from 0.6 (its record says so), the server'\''s lock held as an update holds it: this release starts'
inside "printf '{\"from\":\"%s\",\"to\":\"dev\"}\n' $to > /srv/quire/backups/server/swap.json && chmod 600 /srv/quire/backups/server/swap.json"
# When each site's containers started, before: this release's first start makes them again once
started_at() { inside "docker inspect $1 --format '{{.State.StartedAt}}'"; }
jane_started=$(started_at jane-php-1)
kim_started=$(started_at kim-php-1)
# An update holds the server's lock, alone, from before it starts the release until that release runs
# (ServerUpdater::swap): its agent's start finds every site's operations refused. Here a session of
# PostgreSQL's holds it, for 150 s, across this release's start. This release's files first, and its
# PostgreSQL made again with them (its files' label differs from 0.6's): a start that makes PostgreSQL
# again ends the session, and the lock with it, as it ends an update's.
move_here
inside 'cd /srv/quire/server && docker compose --env-file server.env up --detach --no-build --no-deps --wait --wait-timeout 300 database 2>&1' > "$logs"/up-database.log || { sed 's/^/    /' "$logs"/up-database.log; echo "PostgreSQL didn't start with this release's files: the lock can't be taken, and the rest of this run can't check anything."; exit 1; }
postgres_password=$(inside "sed -n 's/^QUIRE_SERVER_POSTGRES_PASSWORD=//p' /srv/quire/server/server.env" | tr -d "'")
inside "docker exec -d -e PGPASSWORD=$postgres_password quire-server-database-1 psql -U postgres -d quire_server -Atc \"SELECT pg_advisory_lock(hashtextextended('quire-server:server', 0)), pg_sleep(150)\""
# Whether that lock is held, alone: an advisory lock's 64-bit key is its classid and objid
held() { [ "$(inside "docker exec -e PGPASSWORD=$postgres_password quire-server-database-1 psql -U postgres -d quire_server -Atc \"SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND granted AND mode = 'ExclusiveLock' AND (classid::bigint << 32 | objid::bigint) = hashtextextended('quire-server:server', 0)\"" 2>/dev/null)" = 1 ]; }
for _ in $(seq 20); do held && break; sleep 0.5; done
check 'the server'\''s lock is held, as by an update' held
database_id=$(inside "docker inspect quire-server-database-1 --format '{{.Id}}'")
inside 'quire-server up 2>&1' > "$logs"/up-rollback.log || sed 's/^/    /' "$logs"/up-rollback.log
check 'PostgreSQL ran on through its start, the lock with it' "[ \"\$(inside \"docker inspect quire-server-database-1 --format '{{.Id}}'\")\" = '$database_id' ]"
inside 'rm -f /srv/quire/backups/server/swap.json'
started || true
inside 'quire-server logs agent 2>&1 | grep -v "^ *$" | tail -12' | sed 's/^/    /'
# Its start found the lock held: the sites are left for its rounds, said once
for _ in $(seq 60); do inside 'quire-server logs agent 2>&1' | tr -s ' \n' '  ' | grep -q 'is written again once the server.s update' && break; sleep 2; done
inside 'quire-server logs agent 2>&1' > "$logs"/agent-start.log || true
check 'its start finds the lock held, and leaves the sites for its rounds' "said $logs/agent-start.log 'is written again once the server.s update' # $logs/agent-start.log"
check 'the sites are still served meanwhile' 'served jane && served kim'
# Once the lock is released (as the update does once this release runs), a round brings them up to date
for _ in $(seq 40); do held || break; sleep 5; done
for _ in $(seq 36); do inside 'quire-server logs agent 2>&1' | tr -s ' \n' '  ' | grep -q 'is written as this release does' && break; sleep 5; done
inside 'quire-server logs agent 2>&1' > "$logs"/agent-retry.log || true
check 'a round brings them up to date once the lock is released' "said $logs/agent-retry.log 'compose.server.yaml of .*\"jane\".* is written as this release does' && said $logs/agent-retry.log 'compose.server.yaml of .*\"kim\".* is written as this release does' # $logs/agent-retry.log"
check 'and no site'\''s compose.server.yaml is said to have failed' "! said $logs/agent-retry.log 'couldn.t be written again' # $logs/agent-retry.log"
check 'each site'\''s containers were made again (started anew)' "[ \"\$(started_at jane-php-1)\" != '$jane_started' ] && [ \"\$(started_at kim-php-1)\" != '$kim_started' ]"
check 'its first step passed, from 0.6' "[ \"\$(inside \"docker inspect quire-server-update-from-0.6-or-later-1 --format '{{.State.ExitCode}}'\")\" = 0 ]"
check 'the agent is this checkout'\''s' "inside 'quire-server version' | grep -q 'built from a checkout'"
# The gate this checkout pins, by its digest (compose.yaml)
gate_pin=$(grep -o 'ghcr.io/yorvolabs/yorvogate:[^ ]*' "$here"/compose.yaml | head -1)
check "its gate is the checkout's, ${gate_pin#ghcr.io/yorvolabs/}" "inside \"docker inspect quire-server-gate-1 --format '{{.Config.Image}}'\" | grep -qF '$gate_pin'"
inside 'docker exec quire-server-gate-1 yorvogate check --docker --config /etc/yorvogate/yorvogate.yaml 2>&1' > "$logs"/gate-check.log || true
sed 's/^/    /' "$logs"/gate-check.log
check 'the gate'\''s own check passes on this Docker (its seccomp, AppArmor, runtime)' "inside 'docker exec quire-server-gate-1 yorvogate check --docker --config /etc/yorvogate/yorvogate.yaml' >/dev/null 2>&1"
# The gate's image has no shell or tools: its volume is read from PostgreSQL's (on the machine already)
gate_state() { inside "docker run --rm --network none -v quire-server_gate_state:/state:ro --entrypoint $1 \$(docker inspect quire-server-database-1 --format '{{.Config.Image}}') $2"; }
gate_state ls '-ln /state' | sed 's/^/    /' || true
check 'its state file is the gate'\''s own: root'\''s, readable by it only' "[ \"\$(gate_state stat '-c %u:%a /state/state.json')\" = '0:600' ]"
# From YorvoGate 0.5 its state file is version 2: once, at WARN, it says it keeps nothing of the one an
# older gate wrote (version 1), and the scopes, all valid, are read again. Anything else about it is wrong.
inside 'docker logs quire-server-gate-1 2>&1' > "$logs"/gate-state.log || true
check 'the gate says of its state file only that it doesn'\''t keep version 1, once' "state_said_once $logs/gate-state.log WARN 'version 1 isn.t one this build reads (2)' # $logs/gate-state.log"
check 'both sites are served on this checkout' 'served jane && served kim'
check 'each site has its name "edge.<domain>" on its link, and no other' "names jane-php-1 | grep -q 'edge.jane.test.quire.internal' && names kim-php-1 | grep -q 'edge.kim.test.quire.internal' && ! names jane-php-1 | grep -Eq '[:,]jane.test.quire.internal' && ! names kim-php-1 | grep -Eq '[:,]kim.test.quire.internal'"
inside 'quire-server site:add jane-shop --domain=jane-shop.test --admin-email=shop@example.com --title="Shop" 2>&1' > "$logs"/add-nested.log || true
check 'a new site whose name nests with another'\''s is refused, before anything is made' "said $logs/add-nested.log '\"jane-shop\" and the site \"jane\" would nest' && ! inside 'test -e /srv/quire/sites/jane-shop' && ! inside 'quire-server site:list' | grep -q jane-shop # $logs/add-nested.log"
check 'every container was made again under the gate (Docker'\''s built-in seccomp profile)' "[ -z \"\$(inside \"docker ps -q --filter label=com.quirecms.server.site | xargs docker inspect --format '{{.Name}} {{json .HostConfig.SecurityOpt}}'\" | grep -v seccomp=builtin)\" ]"
check 'a site'\''s container runs its image by ID, as the gate names it to Docker' "inside \"docker inspect jane-php-1 --format '{{.Config.Image}}'\" | grep -Eq '^(quire-sites/jane/php-prod@)?sha256:[0-9a-f]{64}\$'"
check 'a site'\''s own command goes through its scope' "inside 'quire-server site:console kim quire:about 2>&1' | grep -q 'Quire'"
inside 'docker logs quire-server-gate-1 2>&1' > "$logs"/gate-here.log || true
check 'the gate refused no site'\''s request on its way here' "! grep -E '\"status\": ?4(01|03)' $logs/gate-here.log | grep -q '\"scope\"'"

echo "== The update rolls back: $to's files put back, as the updater does"
put_back
inside 'quire-server up 2>&1' > "$logs"/up-back.log || sed 's/^/    /' "$logs"/up-back.log
started || true
inside 'quire-server logs agent 2>&1 | grep -v "^ *$" | tail -12' | sed 's/^/    /'
check "it runs $to, its gate ${to_gate#ghcr.io/yorvolabs/}" "inside 'quire-server version' | grep -q \"^Quire Server $to\" && inside \"docker inspect quire-server-gate-1 --format '{{.Config.Image}}'\" | grep -qF '$to_gate'"
inside 'docker logs quire-server-gate-1 2>&1' > "$logs"/gate-back.log || true
# What the gate said of the sites, and what it refused of them. Not YorvoGate 0.3's warning at its
# start that the scope files have no version yet (it names the sites and says 0.4 "refuses them").
grep -E 'jane|kim' "$logs"/gate-back.log | tail -40 > "$logs"/gate-back-sites.log || true
grep -iE 'refus|unknown field' "$logs"/gate-back-sites.log | grep -v 'scope files have no version' > "$logs"/gate-back-refused.log || true
check 'its gate read every site'\''s scope (this release left them as 0.6 reads them)' "[ ! -s $logs/gate-back-refused.log ] # $logs/gate-back-refused.log"
# Why a site wouldn't be served, in CI's log: what the front door answers at once and a minute later,
# what it said, and each container's networks and names
{
	for site in jane kim; do echo "$site at once: $(inside "curl -sk --resolve $site.test:443:127.0.0.1 -o /dev/null -w '%{http_code}' https://$site.test/" 2>&1) $(served $site && echo served || echo 'not served')"; done
	waited=0
	until { served jane && served kim; } || [ $waited -ge 60 ]; do sleep 5; waited=$((waited + 5)); done
	for site in jane kim; do echo "$site after ${waited}s: $(inside "curl -sk --resolve $site.test:443:127.0.0.1 -o /dev/null -w '%{http_code}' https://$site.test/" 2>&1) $(served $site && echo served || echo 'not served')"; done
} > "$logs"/served-back.log 2>&1
inside 'docker logs quire-server-front-1 2>&1 | tail -40' > "$logs"/front-back.log 2>&1 || true
# The agent's own since the rollback (its container is 0.6.1's, made by that start): whether its rounds
# put the front door back on each site's link, and anything that went wrong
inside 'docker logs quire-server-agent-1 2>&1' | grep -iE 'back on its link|error|exception|fail|warn|refus|link' > "$logs"/agent-back.log 2>&1 || true
{
	inside "docker ps -a --format '{{.Names}} {{.Image}} {{.Status}}'"
	for container in quire-server-front-1 jane-php-1 kim-php-1; do echo "$container: $(names $container 2>&1)"; done
} > "$logs"/containers-back.log 2>&1 || true
check "both sites are served by $to's front door again, with no deploy" "grep -q 'jane at once: 200 served' $logs/served-back.log && grep -q 'kim at once: 200 served' $logs/served-back.log # $logs/served-back.log $logs/agent-back.log $logs/front-back.log $logs/containers-back.log $logs/gate-back-sites.log"
check 'a site'\''s own command works through its scope' "inside 'quire-server site:console jane quire:about 2>&1' | grep -q 'Quire'"

# An update to this release whose start makes PostgreSQL again (this release's files label differs from
# $to's): the update's lock ends with PostgreSQL's session, while this release's agent starts. Its record
# and its updater, of $to's image (the release updated from, not this one's), hold the sites all the same.
# Then its version check fails: the updater puts $to back, over sites this release never touched.
echo "== An update that makes PostgreSQL again: its record holds the sites, and its rollback finds them as they were"
inside "printf '{\"from\":\"%s\",\"to\":\"dev\"}\n' $to > /srv/quire/backups/server/swap.json && chmod 600 /srv/quire/backups/server/swap.json"
updater_image=$(inside "docker inspect quire-server-agent-1 --format '{{.Config.Image}}'")
inside "docker run --detach --name quire-server-updater --label com.docker.compose.project=quire-server --label com.docker.compose.service=updater --network none --entrypoint sleep $updater_image 900" >/dev/null
check "its updater runs, of $to's image" "inside \"docker inspect quire-server-updater --format '{{.State.Running}} {{.Config.Image}}'\" | grep -q '^true ghcr.io/quirecms/server@sha256:'"
overrides() { inside 'sha256sum /srv/quire/sites/jane/compose.server.yaml /srv/quire/sites/kim/compose.server.yaml'; }
overrides_before=$(overrides)
jane_started=$(started_at jane-php-1)
kim_started=$(started_at kim-php-1)
untouched() { [ "$(overrides)" = "$overrides_before" ] && [ "$(started_at jane-php-1)" = "$jane_started" ] && [ "$(started_at kim-php-1)" = "$kim_started" ]; }
database_id=$(inside "docker inspect quire-server-database-1 --format '{{.Id}}'")
move_here
inside 'quire-server up 2>&1' > "$logs"/up-record.log || sed 's/^/    /' "$logs"/up-record.log
started || true
check 'PostgreSQL was made again by its start: no lock of the update'\''s is left' "[ \"\$(inside \"docker inspect quire-server-database-1 --format '{{.Id}}'\")\" != '$database_id' ]"
for _ in $(seq 60); do inside 'quire-server logs agent 2>&1' | tr -s ' \n' '  ' | grep -q 'is written again once the server.s update' && break; sleep 2; done
inside 'quire-server logs agent 2>&1' > "$logs"/agent-record.log || true
check 'its start leaves the sites to its rounds' "said $logs/agent-record.log 'is written again once the server.s update' # $logs/agent-record.log"
# Its rounds come each minute: one at least, and still nothing of the sites changes
sleep 75
inside 'quire-server logs agent 2>&1' > "$logs"/agent-record.log || true
check 'a round later, its sites are as they were: their compose.server.yaml, their containers' "untouched # $logs/agent-record.log"
check 'and no round wrote them' "! said $logs/agent-record.log 'is written as this release does' # $logs/agent-record.log"
# Held because its updater was found running, not because Docker couldn't be asked: a round's problems
# say neither that, nor that the update was cut short
inside 'quire-server status 2>&1' > "$logs"/status-record.log || true
check 'its updater is found running, through the gate: no problem of the update'\''s' "said $logs/status-record.log 'problem\\|No problems' && ! said $logs/status-record.log 'key server.update.unknown' && ! said $logs/status-record.log 'key server.update.cut-short' # $logs/status-record.log"
# Its version check fails: the updater puts $to back and starts it, then removes its record, and ends
put_back
inside 'quire-server up 2>&1' > "$logs"/up-record-back.log || sed 's/^/    /' "$logs"/up-record-back.log
inside 'rm -f /srv/quire/backups/server/swap.json && docker rm --force quire-server-updater' >/dev/null
started || true
check "it runs $to again, its sites as they were: nothing of the release that failed" "inside 'quire-server version' | grep -q \"^Quire Server $to\" && untouched"
check 'both sites are served' 'served jane && served kim'

# A record the machine's stop left behind (no updater runs): it holds nothing, and says so
echo "== An update's record left behind: nothing held, and a problem"
inside "printf '{\"from\":\"%s\",\"to\":\"dev\"}\n' $to > /srv/quire/backups/server/swap.json && chmod 600 /srv/quire/backups/server/swap.json"
move_here
inside 'quire-server up 2>&1' > "$logs"/up-left.log || sed 's/^/    /' "$logs"/up-left.log
started || true
for _ in $(seq 45); do [ "$(overrides)" != "$overrides_before" ] && inside 'quire-server status 2>&1' | grep -q 'key server.update.cut-short' && break; sleep 4; done
inside 'quire-server status 2>&1' > "$logs"/status-left.log || true
inside 'quire-server logs agent 2>&1' > "$logs"/agent-left.log || true
check 'the sites aren'\''t held: this release writes their compose.server.yaml' "[ \"\$(overrides)\" != \"$overrides_before\" ] # $logs/agent-left.log"
check 'the update is said cut short, with how to undo it' "said $logs/status-left.log 'key server.update.cut-short' && ! said $logs/status-left.log 'key server.update.unknown' # $logs/status-left.log"
# Back to $to, as this job ends there
inside 'rm -f /srv/quire/backups/server/swap.json'
put_back
inside 'quire-server up 2>&1' > "$logs"/up-left-back.log || sed 's/^/    /' "$logs"/up-left-back.log
started || true
check "it runs $to again, both sites served" "inside 'quire-server version' | grep -q \"^Quire Server $to\" && served jane && served kim"

# The way a server on 0.7 comes to this release, and back: its gate is YorvoGate 0.4.0, whose state file
# is version 1. With $to's own updater first (a published release, its signatures checked).
next=${E2E_ROLLBACK_NEXT:-0.7.3}
echo "== $to updates itself to Quire Server $next"
inside "quire-server update --to=$next --yes 2>&1" > "$logs"/update-next.log || true
sed 's/^/    /' "$logs"/update-next.log | tail -6
started || true
next_gate=$(machine_gate)
check "it runs Quire Server $next, its gate ${next_gate#ghcr.io/yorvolabs/}" "inside 'quire-server version' | grep -q \"^Quire Server $next\\\$\" && inside \"docker inspect quire-server-gate-1 --format '{{.Config.Image}}'\" | grep -qF '$next_gate'"
check 'jane and kim are served' 'served jane && served kim'
archive

echo "== It moves to this checkout, from $next: its gate keeps nothing of $next's state file, once"
inside "printf '{\"from\":\"%s\",\"to\":\"dev\"}\n' $next > /srv/quire/backups/server/swap.json && chmod 600 /srv/quire/backups/server/swap.json"
move_here
inside 'quire-server up 2>&1' > "$logs"/up-next.log || sed 's/^/    /' "$logs"/up-next.log
inside 'rm -f /srv/quire/backups/server/swap.json'
started || true
check "its gate is the checkout's, ${gate_pin#ghcr.io/yorvolabs/}" "inside \"docker inspect quire-server-gate-1 --format '{{.Config.Image}}'\" | grep -qF '$gate_pin'"
inside 'docker logs quire-server-gate-1 2>&1' > "$logs"/gate-next.log || true
check 'the gate says of its state file only that it doesn'\''t keep version 1, once' "state_said_once $logs/gate-next.log WARN 'version 1 isn.t one this build reads (2)' # $logs/gate-next.log"
check 'both sites are served on this checkout' 'served jane && served kim'
check 'the gate refused no site'\''s request on its way here' "! grep -E '\"status\": ?4(01|03)' $logs/gate-next.log | grep -q '\"scope\"'"
check 'the front door reads this checkout'\''s files, and status finds them the release'\''s' 'front_files_match && no_drift'

echo "== The update rolls back: $next's files put back, as the updater does"
put_back
inside 'quire-server up 2>&1' > "$logs"/up-next-back.log || sed 's/^/    /' "$logs"/up-next-back.log
started || true
check "it runs $next, its gate ${next_gate#ghcr.io/yorvolabs/}" "inside 'quire-server version' | grep -q \"^Quire Server $next\" && inside \"docker inspect quire-server-gate-1 --format '{{.Config.Image}}'\" | grep -qF '$next_gate'"
inside 'docker logs quire-server-gate-1 2>&1' > "$logs"/gate-next-back.log || true
# YorvoGate 0.4 reads a state file strictly (no field it doesn't know) before its version: it gets as
# far as the version only because version 2's one new field, the removals at expiry, is left out while
# empty, and no scope of the server's expires. It keeps nothing of it, says so once at ERROR as it writes
# the file again in its own format, and reads every scope from its file: it loses no site's claims.
check 'the gate says of its state file only that it doesn'\''t keep version 2, once' "state_said_once $logs/gate-next-back.log ERROR 'version 2 isn.t one this build reads (1)' # $logs/gate-next-back.log"
grep -E 'jane|kim' "$logs"/gate-next-back.log | grep -iE 'refus|unknown field' > "$logs"/gate-next-back-refused.log || true
check 'its gate read every site'\''s scope' "[ ! -s $logs/gate-next-back-refused.log ] # $logs/gate-next-back-refused.log"
waited=0
until { served jane && served kim; } || [ $waited -ge 60 ]; do sleep 5; waited=$((waited + 5)); done
check "both sites are served by $next again, with no deploy" 'served jane && served kim'
check 'a site'\''s own command works through its scope' "inside 'quire-server site:console jane quire:about 2>&1' | grep -q 'Quire'"
check "the front door reads $next's files again" front_files_match

# The way a server on 0.10 comes to this release, and back: its gate is YorvoGate 0.5.4, whose state file
# is version 2, as this release's. Each gate reads what the other wrote and keeps it, so neither says
# anything of it. With $next's own updater first (a published release, its signatures checked).
latest=${E2E_ROLLBACK_LATEST:-0.10.1}
echo "== $next updates itself to Quire Server $latest"
inside "quire-server update --to=$latest --yes 2>&1" > "$logs"/update-latest.log || true
sed 's/^/    /' "$logs"/update-latest.log | tail -6
started || true
latest_gate=$(machine_gate)
check "it runs Quire Server $latest, its gate ${latest_gate#ghcr.io/yorvolabs/}" "inside 'quire-server version' | grep -q \"^Quire Server $latest\\\$\" && inside \"docker inspect quire-server-gate-1 --format '{{.Config.Image}}'\" | grep -qF '$latest_gate'"
check 'jane and kim are served' 'served jane && served kim'
# The state file holds both sites' scopes, in the version both gates read
state_held() { gate_state cat /state/state.json > "$1" && grep -q '"version": 2' "$1" && grep -q '"jane": {' "$1" && grep -q '"kim": {' "$1"; }
check 'its gate holds both sites in its state file' "state_held $logs/state-latest.json # $logs/state-latest.json"
# A gate that started (its log isn't empty) and said nothing of its state file: it kept what it read
state_kept() { [ -s "$1" ] && [ "$(state_said "$1" | wc -l)" -eq 0 ]; }
archive

# This checkout's gate checks the running server's settings and sites first, beside the running gate: what
# it would refuse, and each container that wouldn't start again under it
beside="docker run --rm --network none --user 0:59990 --group-add 0 --cap-drop ALL --volumes-from quire-server-gate-1 $gate_pin check --docker --config /etc/yorvogate/yorvogate.yaml"
inside "$beside 2>&1" > "$logs"/gate-before.log && before=yes || before=no
sed 's/^/    /' "$logs"/gate-before.log
check "the checkout's gate takes this server's settings and sites, before the update" "[ $before = yes ] && grep -q '2 scopes' $logs/gate-before.log # $logs/gate-before.log"

echo "== It moves to this checkout, from $latest: its gate keeps $latest's state file"
inside "printf '{\"from\":\"%s\",\"to\":\"dev\"}\n' $latest > /srv/quire/backups/server/swap.json && chmod 600 /srv/quire/backups/server/swap.json"
move_here
inside 'quire-server up 2>&1' > "$logs"/up-latest.log || sed 's/^/    /' "$logs"/up-latest.log
inside 'rm -f /srv/quire/backups/server/swap.json'
started || true
check "its gate is the checkout's, ${gate_pin#ghcr.io/yorvolabs/}" "inside \"docker inspect quire-server-gate-1 --format '{{.Config.Image}}'\" | grep -qF '$gate_pin'"
inside 'docker logs quire-server-gate-1 2>&1' > "$logs"/gate-latest.log || true
check 'the gate says nothing of its state file: it keeps it' "state_kept $logs/gate-latest.log # $logs/gate-latest.log"
check 'both sites are served on this checkout' 'served jane && served kim'
check 'the gate refused no site'\''s request on its way here' "! grep -E '\"status\": ?4(01|03)' $logs/gate-latest.log | grep -q '\"scope\"'"
check 'its state file still holds both sites' "state_held $logs/state-here.json # $logs/state-here.json"

echo "== The update rolls back: $latest's files put back, as the updater does"
put_back
inside 'quire-server up 2>&1' > "$logs"/up-latest-back.log || sed 's/^/    /' "$logs"/up-latest-back.log
started || true
check "it runs $latest, its gate ${latest_gate#ghcr.io/yorvolabs/}" "inside 'quire-server version' | grep -q \"^Quire Server $latest\" && inside \"docker inspect quire-server-gate-1 --format '{{.Config.Image}}'\" | grep -qF '$latest_gate'"
inside 'docker logs quire-server-gate-1 2>&1' > "$logs"/gate-latest-back.log || true
check 'the gate says nothing of its state file: it keeps what this release wrote' "state_kept $logs/gate-latest-back.log # $logs/gate-latest-back.log"
check 'its state file still holds both sites' "state_held $logs/state-latest-back.json # $logs/state-latest-back.json"
grep -E 'jane|kim' "$logs"/gate-latest-back.log | grep -iE 'refus|unknown field' > "$logs"/gate-latest-back-refused.log || true
check 'its gate read every site'\''s scope' "[ ! -s $logs/gate-latest-back-refused.log ] # $logs/gate-latest-back-refused.log"
waited=0
until { served jane && served kim; } || [ $waited -ge 60 ]; do sleep 5; waited=$((waited + 5)); done
check "both sites are served by $latest again, with no deploy" 'served jane && served kim'
check 'a site'\''s own command works through its scope' "inside 'quire-server site:console jane quire:about 2>&1' | grep -q 'Quire'"
check "the front door reads $latest's files again" front_files_match
fi

if want adopt; then
echo '== Removing the adopted site'
inside 'quire-server site:remove demo --yes 2>&1' | sed 's/^/    /'
check 'its final backup is kept' "inside 'ls /srv/quire/backups/demo/final-*.tar'"
check 'its containers and its own database'\''s volume are gone' "! inside 'docker ps -a --format \"{{.Names}}\"' | grep -q '^demo-' && ! inside 'docker volume ls -q' | grep -q '^demo_database_data\$'"
check 'the server'\''s PostgreSQL still runs' "inside 'quire-server ps --format \"{{.Service}} {{.Health}}\"' | grep -q 'database healthy'"
fi

# Every refusal of the gate that runs at the end, by its code: what this part asked for that it doesn't get
echo '== What the gate refused, by its last log'
inside 'docker logs quire-server-gate-1 2>&1' > "$logs"/gate-end.log || true
grep -E '"msg": ?"refused' "$logs"/gate-end.log | sed -n 's/.*"code": *"\([^"]*\)".*/\1/p' | sort | uniq -c | sed 's/^/    /'
grep -E '"msg": ?"refused' "$logs"/gate-end.log | head -40 | cut -c1-600 | sed 's/^/    | /'

echo
if [ "$failures" -eq 0 ]; then echo 'All checks passed.'; else echo "$failures check(s) failed."; exit 1; fi
