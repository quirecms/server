#!/bin/sh
# A failed end-to-end run's evidence, from its machine (Docker-in-Docker): the server's operations with
# each one's whole log (a site's build and Composer's output are in its operation's), the agent's log
# and the machine's containers. run.sh runs it when a run fails; CI also runs it on a machine that a
# stopped run left behind (a hung part, ended by its timeout, never gets to its own clean-up). Best
# effort: the machine may be half set up, or gone. Only the run's own throwaway secrets can be in it.
#
#   tests/e2e/evidence.sh <machine> <dir>
set -u

machine=${1:?Usage: tests/e2e/evidence.sh <machine> <dir>}
dir=${2:?Usage: tests/e2e/evidence.sh <machine> <dir>}

mkdir -p "$dir" || exit 0
docker inspect "$machine" >/dev/null 2>&1 || exit 0
inside() { timeout 60 docker exec "$machine" sh -c "$1"; }

# The quickest and most telling first: a stopped run may be ended again while this runs
inside 'quire-server operations --limit=500 2>&1' >"$dir"/operations.txt
inside 'docker ps -a --format "{{.Names}} {{.Image}} {{.Status}}" 2>&1' >"$dir"/containers.txt
for id in $(grep -oE '^ +[0-9a-f]{8} ' "$dir"/operations.txt | tr -d ' '); do
	inside "quire-server operations $id 2>&1" >"$dir/operation-$id.txt"
done
inside 'docker logs --tail 2000 quire-server-agent-1 2>&1' >"$dir"/agent.log
exit 0
