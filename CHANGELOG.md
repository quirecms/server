# Changelog

All notable changes to Quire Server. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/). A release is made from a section here: its version's section is its notes.

## [Unreleased]

### Fixed

- **An update of the server no longer fails because it met the server's own upkeep of a site.** An update, an undo, or an upgrade of PostgreSQL started soon after another could be refused with "An operation on a site runs", with nothing in "quire-server operations" to wait for. It now waits for what is being done to a site to finish, a minute at most, and nothing starts on another site meanwhile. If that takes longer, it's still refused with nothing changed, and says what it may be. A backup of every site isn't waited for: it's refused at once, and named. The night's backups and automatic updates of sites don't start while an update of the server waits or runs: they're made after it. An update to this release is still made by the release before it, so it's refused as before: try again after a minute.
- **An upgrade of PostgreSQL copies a site added while it was being prepared.** The list of databases was made before its backup, so a site added after that would have been missing from the new PostgreSQL. It's made again once nothing can change.
- **`quire-server update --undo --no-interaction` says it did nothing.** It ended without a word, as if it had worked. It now fails and names `--yes`, and so does `database:upgrade`.
- **A build no longer fails because GitHub refused one package's download for a moment.** Only a server error or a cut connection was tried again. Now any refused download is, once, after half a minute, except one that isn't there (404). If it's refused again, the error names the package and gives the host's whole reason, where it blamed the site's code and showed the end of a sentence ("error persists..").

## [0.10.1] - 2026-12-31

The Docker gate moves to YorvoGate 0.5.4, a security release, and the server's own packages get their security fixes. It updates a server on 0.6.0 or later.

### Updating

- **From 0.10.0:** `quire-server update --to=0.10.1`, in a quiet hour. The agent and the Docker gate start again on their new images; the front door and the shared PostgreSQL are the same as in 0.10.0 and keep running, and so do the sites.
- **From 0.6.0 to 0.9.0:** the same command, but read the "Updating" of the releases in between first: what they say applies to you.
- **From 0.5 or older:** update to 0.6.1 first (`quire-server update --to=0.6.1`), then to 0.10.1.
- **Nothing to change in a site's files.** What YorvoGate 0.5.4 asks to check before an update, a site's network that names its own subnet, the server refuses already for a site that has no addresses assigned.
- **`quire-server update --undo` back to 0.10.0** gives the server YorvoGate 0.5.3 again, which reads the same state file and keeps every site's scope. It's a way back from a broken update, not a place to stay.

### Security

- **The Docker gate is YorvoGate 0.5.4** (from 0.5.3), pinned by digest and checked against its release workflow's signature for its tag. It refuses two kinds of request that 0.5.3 took: an `image.load` of anything but an archive that is certainly a tar, plain or compressed with gzip or bzip2, to its last byte (`load.invalid`), and a network with addresses of its own from a scope whose file has no `subnets` (`policy.network`). What BuildKit writes is taken as before, so sites build as they did. An image name loaded earlier stays: see [its release notes](https://github.com/yorvolabs/yorvogate/releases/tag/v0.5.4).
- **egulias/email-validator 4.0.7** (from 4.0.5), which checks the addresses the server's notification emails go to. It fixes flaws published on 2026-12-28 ([GHSA-gqww-hx7q-rvqm](https://github.com/egulias/EmailValidator/security/advisories/GHSA-gqww-hx7q-rvqm), [GHSA-8fc8-4g95-gg3h](https://github.com/egulias/EmailValidator/security/advisories/GHSA-8fc8-4g95-gg3h)). Those addresses come from the server's owner only, so nobody else could use them.
- **Composer 2.11.4** (from 2.11.3), which works out the versions a site's updates and added packages bring. It fixes security flaws, among them project code that ran in spite of `--no-plugins` and `--no-scripts` ([GHSA-9hpw-685q-356f](https://github.com/composer/composer/security/advisories/GHSA-9hpw-685q-356f)). The server gives Composer a site's `composer.json` and `composer.lock` files, not its code.

## [0.10.0] - 2026-12-25

Updating Quire is all an owner does: the server moves everything Quire runs on with it, Symfony included, and the lines in the site's own themes and extensions that hold it back. Quire 0.7 needs this release. It updates a server on 0.6.0 or later.

### Updating

- **From 0.9.0:** `quire-server update --to=0.10.0`. Only the agent changes: the Docker gate, the front door and the shared PostgreSQL are the same as in 0.9.0 and keep running, and so do the sites.
- **From 0.6.0 to 0.8.0:** the same command, but read 0.9.0's "Updating" first: what it says applies to you.
- **From 0.5 or older:** update to 0.6.1 first (`quire-server update --to=0.6.1`), then to 0.10.0.
- **`quire-server update --undo` back to 0.9.0** gives you a server that doesn't know server contract 3. Undo it before you take a site to Quire 0.7: with 0.9.0, such a site keeps running, but its updates, deploys and rebuilds are refused or rolled back until the server is on 0.10.0 again.

### Fixed

- **Updating Quire no longer fails over a package Quire itself uses.** A site's `composer.json` kept the Symfony version its Quire came with ("8.1.*"), so a Quire that runs on a newer Symfony was refused. An update to Quire 0.7 or later now moves those lines too, for sites made by any earlier release: `quire/site` takes their place. Lines you added or changed stay as they are, and a package you added that can't go along is named.
- **A site with a theme or extension of its own can be updated.** Composer didn't find them (`themes/*`, `extensions/*`), so every update of such a site failed. And each names the Quire it was made with (`"quire/core": "^0.6"`), which would have refused the next one: an update to another release moves those lines, shows each with its file, and puts them back with everything else when it's rolled back or undone. It shows that they can be installed together, not that the theme works with the new Quire: look at your pages afterwards.
- **A known vulnerability without a fix no longer blocks every other update of a site.** The update goes on with the ones the site has already, never a new one, and shows what stays affected. Packages known as malware stay refused.

### Changed

- **The server keeps server contract 3:** sites on Quire 0.7 and later rely on the server moving the lines Quire wrote in their `composer.json`. Sites on earlier contracts run as before.

## [0.9.0] - 2026-12-18

The Docker gate moves to YorvoGate 0.5.3, a security release, and serves its health and metrics to one host group; a site's services may no longer set their own hostname. It updates a server on 0.6.0 or later.

### Updating

- **Check first that no site's compose file sets `hostname` or `domainname`:** `grep -nE '^\s+(hostname|domainname):' /srv/quire/sites/*/compose*.y*ml`. A site that does is refused the next time the server builds or starts it, until the line is removed.
- **From 0.6.0 or later:** `quire-server update --to=0.9.0`, in a quiet hour. The Docker gate and the shared PostgreSQL start again on their new images: sites keep answering, but those on the shared database answer with errors until it's back.
- **The gate's monitoring socket is optional.** Nothing changes until a group with ID 59990 (or `QUIRE_SERVER_GATE_MONITOR_GID`'s) exists; until then `quire-server up` says so as a warning.
- **`quire-server update --undo` back to 0.8.0** gives the server YorvoGate 0.5.0 again, which reads the same state file and keeps every site's scope. It's a way back from a broken update, not a place to stay: 0.5.0 has the flaws this release fixes. The end-to-end tests undo an update to 0.8.0 and run a site on it.
- **From 0.5 or older:** update to 0.6.1 first (`quire-server update --to=0.6.1`), then to 0.9.0.

### Added

- **The Docker gate's health and metrics, for the machine's monitoring.** `/healthz`, `/readyz` and `/metrics` (Prometheus's format) are answered on `/run/quire-gate/admin/admin.sock`, GET only and naming no site, to root and to the members of one group: ID 59990 unless `QUIRE_SERVER_GATE_MONITOR_GID` in `server.env` sets another. Make the group (`groupadd --gid 59990 gate-monitor`) and add your monitoring's user to it; each start's log says who may read the socket (`quire-server logs host-setup`), and `quire-server up` warns when no group has the ID or it isn't `gate-monitor`'s. `quire-server up` and `update` refuse an ID that isn't one, which the gate wouldn't start with. See "Monitoring the Docker gate" in the README.
- **`quire-server status` says when the server doesn't run its release's files.** A release's file edited by hand on the host (the front door's Caddyfile, say) is named, with how to put the release's back. So is a front door, Docker gate or PostgreSQL started with other files than the server's, or still reading an old copy of a file of the server's it mounts (a file written anew, as putting the release's files back writes it, leaves a running container on the copy it started with), with `quire-server up --force-recreate <service>` to make it again (it reads them anyway from its next start: a restart, the machine's). What a container reads is read on the host, through its own view of its files: nothing in it answers for it. Only `status` checks this, on the host: it isn't told by email or webhook.

### Changed

- **A site's services may no longer set `hostname` or `domainname`.** Docker names a site's containers by their service. A site whose compose file sets either is refused the next time the server builds or starts it, with the setting named: remove it from the file.
- **SECURITY.md promises no legal action against good-faith security research,** and spells out its rules: report privately first, test on your own installation, access only what shows the problem, don't degrade the service, and give us reasonable time to fix it before you publish, normally 90 days.
- **An update or deploy that left Quire's migrations pending names Quire 0.6.1 only when the site runs an earlier Quire** (or doesn't say which it runs). One already on 0.6.1 or later runs them as it starts: something else left them.

### Fixed

- **A site's build is tried once more when a host it downloads from can't be reached,** as it already was after a host's error or a connection cut. It waits 30 seconds, and the operation's log says why. A host that doesn't answer at all is now named too, with what to do.
- **Running `install.sh` again on a server it installed, and not updated since, no longer refuses** with a file named `.installed-files.new` as changed: its record of the release's files listed the copy it was being written to.
- **Running `install.sh` again over a release file changed since the install or the last update refuses on every system,** naming the file. Where `sha256sum` is BusyBox's (Alpine), the check failed without a word and the installer went on.

### Security

- **Symfony 8.1.15** (from 8.1.12), with its components at their fixed releases: it fixes flaws published on 2026-12-16 in the HTTP client, request handling, routing, mail and the cache, among them requests whose crafted multipart bodies point uploaded files at any server file, and proxies' credentials sent to HTTPS servers.
- **The Docker gate is YorvoGate 0.5.3** (from 0.5.0), pinned by digest and checked against its release workflow's signature for its tag. Like 0.5.2, it fixes flaws in 0.5.0 and earlier ([GHSA-4qjq-q5mg-84g8](https://github.com/yorvolabs/yorvogate/security/advisories/GHSA-4qjq-q5mg-84g8), critical, fixed in 0.5.1; [GHSA-5fx9-6wcq-2fmp](https://github.com/yorvolabs/yorvogate/security/advisories/GHSA-5fx9-6wcq-2fmp), medium, fixed in 0.5.2): an image archive with a link or special entry is now refused (`load.invalid`), and an object or image that another site's owner label also marks belongs to no site (`scope.object-not-own`). Sites' builds aren't affected: BuildKit writes neither. It leaves out of image lists an image that Docker describes in over 1 MiB, and refuses to create a container, network or volume from a body over 4 MiB; a site's build and deploy, as the end-to-end tests run them, pass under both limits. 0.5.3 is a security release: it refuses two more kinds of request from a site (`policy.network` and `scope.container-host-access`); see its release notes. It's built with Go 1.27.5, which fixes standard-library flaws on paths the gate uses. No configuration change is needed.

## [0.8.0] - 2026-12-05

The Docker gate moves to YorvoGate 0.5.0, with none of its new features turned on, and a site's builder is stopped with Docker's current flag. It updates a server on 0.6.0 or later.

### Updating

- The Docker gate moves to YorvoGate 0.5.0, whose state file is a new format. At its first start it says once, as a warning, that it keeps nothing of the old one ("version 1 isn't one this build reads (2)"), and reads every site's scope again from its file: no site loses anything.
- `quire-server update --undo` back to 0.7, or an update that fails and rolls back, gives the server YorvoGate 0.4.0 again, which can't read the new format either. It says so once, as an error ("version 2 isn't one this build reads (1)"), at its first start, when it writes the file again in its own format, and it reads every site's scope from its file: nothing is lost then either.

### Changed

- **The Docker gate is YorvoGate 0.5.0** (pinned by digest, its signature checked for its release). A site's request for a Docker API version that Docker on the machine doesn't serve is now refused with a reason of its own (`daemon.version-not-served`), before it's checked, instead of with Docker's error after. None of 0.5's new features is turned on: no request is asked of a person, and no site's scope ends at a time or has its objects removed by the gate; a test keeps it so.

### Fixed

- **A site's builder is stopped with Docker's own flag** (`docker container stop --timeout`). Docker 29 still takes the old `--time`, but says it's deprecated each time, and a Docker that drops it would leave every builder running, holding its memory, until the agent starts again.
- **An update or deploy that left Quire's migrations pending says what fixes it:** taking the site to Quire 0.6.1 or later, which runs its enabled extensions' new migrations as it starts.

## [0.7.3] - 2026-12-05

An update or a deploy whose new version starts with migrations left to run is rolled back, instead of kept. With Quire 0.6.0 and earlier, a site's production image skipped the new migrations of its enabled extensions; Quire 0.6.1 runs them, and this release makes sure no site is left running without them. It updates a server on 0.6.0 or later.

### Updating

- Take sites to Quire 0.6.1 or later, not 0.6.0: `quire-server site:update <site> --to=0.6.1`. An update to 0.6.0 of a site whose enabled extensions bring a new migration (quire/privacy does) now fails with "Migrations didn't run as it started", and is rolled back.

### Changed

- **A release is published only once its tag's end-to-end run has passed.** Before, it waited only for its commit's CI checks: a release whose pull request changed only text could be published without an end-to-end run.

### Fixed

- **An update or deploy that leaves migrations pending is rolled back.** A new version that started and answered was kept even when some of its migrations hadn't run (Quire 0.6.0 and earlier skip new migrations of a site's enabled extensions when its production image starts), so the site ran code that expects a database they would change. Once the new version answers, the server reads `quire:about`: any pending migration, Quire's, an extension's or the site's own, fails the update, which is rolled back, with the backup restored when any migration ran. A site keeping server contract 2 or later whose report doesn't say how many of Quire's are pending (its database part failed) fails the update too. A Quire that doesn't report the site's own pending migrations is checked on Quire's only.

## [0.7.2] - 2026-12-04

A site's background jobs are paused while it's updated, rebuilt, deployed or undone, and every restore of a site's backup runs with nothing of the site running: no request or job writes after the backup, into a database half restored, or with the old version's code on the new version's database. Update every server to it before any site goes to Quire 0.6. It updates only a server on 0.6.0 or later.

### Fixed

- **A site is restored with nothing of it running.** Every restore of a site's backup (undoing an update, a rolled back update whose migrations may have run, one put back after the agent was cut short, `backups:restore`, and a restore as a new site) now stops the site's web container and its worker first, and restores in a container of its own, made from the site's image. The site starts again only once its database and files are the backup's. Before, the site kept answering during the restore, and after a failed update its worker ran the old version's code on the new version's database while it was replaced: a request or a job could write into a database half restored. Visitors meanwhile get the front door's "back in a moment" page, as during an update.
- **A failed update that ran only the site's own migrations restores its backup.** Whether an update's migrations ran was decided by Quire's migrations alone, so a site whose own migrations ran was rolled back, and undone, without its backup: its old version ran on the database its new version had changed. Both are counted now. Quire before 0.6.0 doesn't count the site's own, so for its sites the server can't know: every update that fails after the new version started restores the backup, and undoing an update restores it too (after asking).
- **A restore takes away what a newer version added to a site's database.** Restoring a site's backup replaced only the tables the backup has: one its newer version added (outside Quire's own schema, which Quire's restore replaces whole) stayed, so the next update's migration failed on it, and one with a key on an older table stopped the restore partway. Everything in the site's database but Quire's schema is now dropped and restored from the backup in one transaction, as the server's own database already was: a restore that fails changes nothing.
- **After a server update, the front door, the Docker gate and PostgreSQL run the new release's files.** An update replaces the release's files, and a container that wasn't made again kept those it started with: the front door had lost its "back in a moment" page (a site that was down answered a bare 502 after 10 seconds, not 503) and ran the older release's Caddyfile; the gate kept its older policy, PostgreSQL its older logins' rules. Each is now made again when the files it mounts change, and the front door mounts its page as a file. The update to 0.7.2 makes all three again once: every site is offline for about 20 seconds, with no answer at all (the front door itself is made again, so it can't show its page), and about 30 if the update fails and is put back.
- **No operation on a site runs while the server is updated, even when its update makes PostgreSQL again.** An update holds the server's lock on its connection to PostgreSQL, and a start that made PostgreSQL again (its image or its files changed, as on the update to 0.7.2) ended that connection, and the lock with it, while the new release's agent started: the agent could deploy, update or start a site again, and an update that then failed was put back over it. The update's own record now holds sites' operations too, for as long as its updater runs. A record the machine's stop left behind holds nothing, and `status` names it: `quire-server update --undo` puts the server back.
- **A site whose restore is cut short is left stopped.** If the agent stops mid-restore (the machine loses power, its container is killed), its next start marks the site failed, names the backup it was restoring, and doesn't start it on a database that may be half restored: restore it again with `backups:restore`.

### Changed

- **A site's background jobs are paused while it's updated, rebuilt or deployed:** its worker stops before the backup and starts again with the new version, or with the old one when the update is rolled back. No job writes after the backup is taken, and none runs the old version's code on a database the new version's migrations changed, e.g. a write that left out a time the database no longer fills in by itself (Quire 0.6). Jobs queued meanwhile run once it starts again. The site keeps answering until the new version starts, as before. Undoing an update pauses them too, until the site's backup from before the update is restored.
- **A site's job worker gets 30 seconds to finish its job when it's stopped** (an update, a restore), in the Compose file the server writes for each site: every site gets it as the agent starts after the server's update, and is started again with it. With PHP's `pcntl`, which Quire's runtime images have since 2 December 2026 (a site gets it at its next update or rebuild), the worker finishes the job it's running and stops; one still running after 30 seconds is stopped, and the job runs again later. A site's services may take at most 2 minutes to stop (`stop_grace_period`): a site can't hold the server's updates and restores up for longer.
- The agent's image has the Docker CLI 29.10.1, Composer 2.11.3, cosign 3.1.6 and Symfony's HTTP client 8.1.13.

### Upgrading

- **From 0.6.0 or later:** `quire-server update --to=0.7.2`, in a quiet hour: every site is offline for about 20 seconds, with no answer at all, and an uptime monitor may alert. From 0.6, what 0.7.0's notes say about updating from 0.6 applies.
- **From 0.5 or older:** update to 0.6.1 first (`quire-server update --to=0.6.1`), then to 0.7.2.

### Known limits

- **Sites on Quire before 0.6.0 don't say whether their own migrations ran,** so for them the server restores the backup whenever an update fails after its new version started, and when an update is undone (after asking). What visitors and editors wrote since the backup is lost with it. From Quire 0.6.0 on, a site says so, and a failed update that ran no migrations goes back without a restore.
- **A site's migration that can't run in a transaction and fails partway** leaves the migration counts as they were, so rolling the update back doesn't restore the backup: the old version runs on the database the failed migration partly changed.
- **If the agent itself stops while a site's job worker is paused before a restore has begun** (undoing an update, before its backup is restored; `backups:restore`, while it backs the site up first), the worker can stay stopped when the machine or the agent comes back: its jobs wait until the worker starts again.
- **0.7.0's still apply:** the Docker gate runs as root, and an undo to 0.6 leaves sites on this release's containers until 0.6's agent starts again.

## [0.7.1] - 2026-11-28

Updates reach this release: 0.7.0's image said it was 0.7.0-rc.2, so every update to 0.7.0 was refused and rolled back. 0.7.1 is 0.7.0 with that fixed, on Symfony 8.1.12 and restic 0.20.0, which fix security flaws. It updates only a server on 0.6.0 or later.

### Security

- **Backups off the server are made and read with restic 0.20.0** (from 0.19.1). Its restore refuses a snapshot whose folders list a name twice or out of order, which let a snapshot made to harm write outside the folder it was restored into. Only someone who can write to the backups' bucket could make one.
- **The agent runs on Symfony 8.1.12,** which fixes flaws its packages had: among them, the mailer's `require_tls` could be bypassed, and replies injected right after STARTTLS were trusted, by a man in the middle (the server's notification emails go through it). Also fixed: the HTTP client, redirects, and the generation of URLs.

### Fixed

- **A release made from a release candidate says its own version.** 0.7.0 shipped its candidate's image as it was, which said it was 0.7.0-rc.2, so every update to 0.7.0 was refused and rolled back (sites kept running), and a new server installed with it said 0.7.0-rc.2. A release's image is now the candidate's with only its version changed: the same layers, which the release checks for each platform before anything is signed, refusing any other difference. Every release's image is also run before it's signed, and must say it's the release, as an update checks. Update to this release from 0.6.0 or later, 0.7.0 included.
- **A release's arm64 image is scanned for known flaws too.** The scan before signing read only the amd64 image, so a flaw with a fix in the arm64 image's packages didn't stop a release. Each platform is now scanned, and a flaw in either stops it.

### Upgrading

- **From 0.6.0 or 0.6.1:** `quire-server update --to=0.7.1`. What 0.7.0's notes say about updating from 0.6 applies to it: the agent writes every site's scope files and Compose files again, and makes each running site's containers again once, a few seconds offline each.
- **A server installed with 0.7.0** (which says it's 0.7.0-rc.2): `quire-server update --to=0.7.1`.
- **A server whose update to 0.7.0 was rolled back** is on 0.6 and updates as one.
- **From 0.5 or older:** update to 0.6.1 first (`quire-server update --to=0.6.1`), then to 0.7.1.

### Known limits

- **0.7.0's still apply:** the Docker gate runs as root, and an undo to 0.6 leaves sites on this release's containers until 0.6's agent starts again.

## [0.7.0] - 2026-11-24

The Docker gate is YorvoGate 0.4.0, which keeps one site from taking the gate from the others; a new site's name can't nest with another's; an update to a release candidate of Quire is checked against its own release feed; new sites get Quire 0.5; and a release ships the image its release candidate was tested with. It updates only a server on 0.6.0 or later.

### Security

- **The Docker gate is YorvoGate 0.4.0**, pinned by digest and checked against its release workflow's signature for its tag. It keeps one site from taking the gate from the others: image loads are bounded across every site (what an archive decompresses to, its entries, the bytes kept, how many at once), and each site's requests and connections are bounded (64 each). Refusals carry a reason code and the problems found, and every answer has a request ID. Image archives are now kept beside the gate's state, so its `/tmp` volume is gone. Go keeps its heap under 200 MiB, below the gate's 256 MiB.
- **A site's Compose files may not ask for unlimited swap, nor more than twice their memory** (`memswap_limit`), which the gate now refuses. The server says so first, with its own message.
- **A new site's name can't nest with another site's** (`jane` and `jane-shop`, either way round), when it's added, restored as a new site or adopted. Docker's names for one site would start with the other's (`jane-shop-web-1` is both jane's `shop-web` and jane-shop's `web`), so one site could take names that are the other's. The refusal comes before anything is made, and says which site's names. Sites that are already there keep their names, nested or not, and so does restoring a site that was there. `quire-server status` lists each pair, with what the Docker gate does with their names.
- **A Quire release without a feed stops the update.** From 0.1.2 on, every release has one, and the latest release's lists every release before it. So a release GitHub says has no feed, or one the latest release's feed doesn't list, isn't one Quire published. Before, it counted as GitHub not answering, and the update went on unchecked. When GitHub really doesn't answer, it still does, and says so.

### Changed

- **Breaking: this release updates only a server on 0.6.0 or later.** It writes what 0.5's Docker gate and front door can't read, so an update from an older release, or its undo, would leave sites unreachable. Its first step at a start stops such an update before any of its containers runs, and the updater puts the server back as it ran (its output names the step: `update-from-0.6-or-later`). From 0.5 or older, update to 0.6.1 first (`quire-server update --to=0.6.1`), then to this release.
- **New sites get Quire `^0.5`** on a server installed with this release. A server installed before keeps the version its settings name, as it did for 0.4. `quire-server settings:set QUIRE_VERSION=^0.5` gives its new sites 0.5. A site that's already there moves only when its owner updates it: `quire-server site:update <site> --to=0.5.0`.
- **A release ships the image its release candidate was tested with.** A release with candidates was built again from its tag, so the image servers installed could differ from the one tested (packages taken from Alpine on the day). Now its highest candidate's image is signed for the release's tag and shipped as it is. The release is made only on that candidate's commit, and only once the candidate's release and image check out. The scanner that checks every release's image is pinned by digest.
- **A site has one name on its link,** `edge.<domain>.quire.internal`, which the front door asks for. The name releases before 0.6 also gave it (`<domain>.quire.internal`) was kept for an undo to 0.5. This release updates only from 0.6 or later, so that name goes: a site's containers lose it once this release runs (they're made again once), and the front door no longer asks for it.
- **Every scope file the agent writes says its format** (`"version": 1`), as the Docker gate's configuration already did. YorvoGate warns about a scope file without it, and a later release refuses one. The agent writes every site's scope again at its start, so a server's files carry it once it runs this release.
- **Getting ready for a Docker gate that doesn't run as root.** The scope files the agent writes are now readable by the gate's own group (65533), and their folder is closed to everyone else (0750). Each update, and the installer, record the group of Docker's socket in server.env (`QUIRE_SERVER_DOCKER_GID`). The gate still runs as root in this release. A later release runs it as a user of its own, and an undo of that release finds every file as it left it.
- **The agent's image is built on PHP 8.5's latest Alpine image and Docker's command line 29.10.0** (from 29.9.3).

### Fixed

- **After an update of the server, its sites are brought up to date.** At its start, the agent writes every site's Compose file as its release does, and makes a running site's containers again when that changed. An update (or its undo) holds the server's lock until the release it starts runs, so at that start every site was refused, and each warned "couldn't be written again: The server is being updated right now". It was done only at the agent's next start (a reboot, say). So since 0.5 at least, what a release changed in sites' containers waited for that start: 0.6.0's hardening (the Docker gate's seccomp profile, a private cgroup namespace) and this release's one name on the link. The agent now tries such a site again each minute, once the update is done, and says when it's done.
- **A release candidate of Quire is checked against its own release feed.** Updating a site to one newer than Quire's latest release (0.5.0-rc.1 while 0.4.0 was the latest) read only the latest release's feed, which doesn't list it, so its requirements, upgrade notes and code weren't checked ("isn't in Quire's release feed"). The candidate's own feed is now read, signed for its tag.
- `site:packages <site> add <package>` without a version, when no release of the package fits the site, says only to update the site first. It no longer also suggests adding it without a version, which is what was just tried.

### Upgrading

- **From 0.6.0 or 0.6.1:** `quire-server update --to=0.7.0`. At its start, the agent writes every site's scope files again. Within a minute of the update's end, it writes their Compose files again and makes each running site's containers again once, a few seconds offline each, so each has only its name `edge.<domain>` on its link: "quire-server logs agent" says when.
- **A server updated to 0.6 before:** its sites may still run containers made before 0.6, without 0.6.0's hardening (that release's start did it only at the next start of the agent, a reboot for instance). The update to this release makes them again with it.
- **From 0.5 or older:** update to 0.6.1 first (`quire-server update --to=0.6.1`), then to 0.7.0. An update straight to 0.7.0 stops before anything of it starts, and the server runs as it was: the updater's output names the step `update-from-0.6-or-later`.
- **New sites' Quire:** a server installed before this release keeps the version its settings name. `quire-server settings:set QUIRE_VERSION=^0.5` gives its new sites Quire 0.5. A site that's there moves only with `quire-server site:update <site> --to=0.5.0`.
- **Sites whose names nest** (`jane` and `jane-shop`) keep working, and `quire-server status` lists each pair. Only new sites are refused.

### Known limits

- **The Docker gate still runs as root**, so `yorvogate check` warns about its sockets' group (`socket_group: 0`). This release gets the files ready for a gate that doesn't run as root. A later release makes the switch, with an undo that finds this release's files as they were.
- **Undone to 0.6** (`quire-server update --undo`), sites keep running the containers this release made, which 0.6 serves: 0.6's agent writes their Compose files again as 0.6 does only at its next start (a reboot, or `docker restart quire-server-agent-1`), since the undo holds the lock it needs at its first. The scope files keep this release's modes, 0640 in a 0750 folder, which 0.6's gate reads.

## [0.6.1] - 2026-11-22

An undo of the server's update names the settings it puts back, and, undone to 0.5, leaves the machine's update hour and restart as those settings have them.

### Fixed

- `update --undo` names the settings it puts back. The server's settings (server.env) come back as they were before the update, so whatever was set since goes: each one is now listed before it asks, as `settings` shows it (a password only as changed), or it says it couldn't tell. Undone to a release before 0.6, the machine's update hour and restart (`QUIRE_SERVER_OS_UPDATE_HOUR`, `QUIRE_SERVER_REBOOT`) are also put back as those settings have them, the machine's own when they weren't set: before, what 0.6 wrote for them stayed, and 0.5's `status` didn't show it. Docker's updates stay on. This needs the release undone from to be 0.6.1 or later: an undo from 0.6.0 works as its notes say.

### Upgrading

From 0.6.0, nothing to do. From 0.5, as for 0.6.0: see its Upgrading and Known limits (a site whose domain starts with another site's name and a dash, above all).

## [0.6.0] - 2026-11-22

The Docker gate is YorvoGate 0.3.0, Docker, containerd and runc get their fixes with the machine's updates, a managed site's owner adds Quire extensions and themes (`site:packages`), a site restored as a new one leaves the original's email, analytics and storage alone, and only a tag the maintainer signed makes a release.

### Security

- **Docker, containerd and runc get their fixes by themselves**. Docker comes from Docker's own repository, which Ubuntu's automatic updates leave out, so a server kept the Docker it was installed with: sites are held apart by it and the kernel, and runc had container escapes. At each start, the server now adds Docker's repository to the machine's automatic updates, held to the major this release is tested on (29), never downgrading, and never clearing the machine's other origins. It does so only when those updates are on and Docker came from Docker's repository; on another major, nothing of Docker's is moved, and `status` says so.
- **`status` says how the machine gets its updates**, as the machine has them (an operator's own file included), **and, with the notifications, when it misses its fixes:** a restart pending for a newer kernel, Docker, containerd or runc below the oldest release without a known escape, Docker on an untested major, and automatic updates that haven't run for 3 days.
- **A release's image tag (`ghcr.io/quirecms/server:X.Y.Z`) names only an image that passed its scan and was signed.** The image used to be tagged as it was pushed, before either ran; servers install by digest and check the signature, so a failing image was never installed, but its tag named it. It's now pushed by digest, and tagged once scanned and signed.
- **Only a tag the maintainer signed makes a release.** Anyone who could push a tag could have the release workflow build, sign and publish it, and a release's keyless signature proves only that the workflow made it. The workflow now refuses a tag that isn't `vX.Y.Z` or `vX.Y.Z-rc.N`, annotated and signed by a key in `.github/release-signers` as `main` has it, before any step that can publish.
- **SECURITY.md says who the server is for:** whoever can make code run on it is trusted like root, short of a kernel bug and with the machine patched; hosting strangers' code is out of scope, with the four things that cross that line.
- **The Docker gate is YorvoGate 0.3.0** (pinned by its digest, its signature checked), which fixes flaws of 0.2.2 that apply to this server. A site could run a container from another site's image by the image's ID: High here, because the server protects sites' images (`protected_images`). A token taken off a scope kept working until the scope's file changed size. A request could crash the gate for every site (GO-2026-6859). The gate now also writes Docker's built-in seccomp profile and a private cgroup namespace into every site container. At the agent's start after the update, every site's containers that don't have them are made again (a few seconds offline each).
- A site restored as a new one sends no email unless asked. This covers `backups:restore --as`, `--from-server` and `backups:restore-server`, on this server or another. Before, it kept the mailer its backup had, so a drill or a rehearsal could email the original's users from the real sender, with the production token on the copy. "No email" is now written as such (`MAILER_DSN=null://null`), also for `site:mail --none` and a site added to a server without a mailer, so a mailer in the site's own `.env` files can't take over. `--keep-mailer` keeps the backup's mailer, for a real move; `--server-mailer` gives the site this server's. The restore names each site's mailer, without its password.
- No update takes a package re-published as other code under the same version (its tag moved, and Packagist followed it), where Composer would. The night never does, whatever the site's policy: the site's update waits, and `status` names the package and its commits. `site:update` shows it and asks; `--accept-republished` takes it, and is needed with `--yes` or `--all`. A third-party package added with `site:packages` re-published that way stops every update of its site.
- A site restored as a new one doesn't act on the original's other services either. Its Google Analytics is off, so its visits don't count as the original's (`--keep-analytics` keeps it). It isn't restored at all while its stored files are on storage outside it, such as an S3 bucket the original uses too: the copy would change and delete the original's files there, and the restore would first write the backup's files there (`--shared-storage` restores it anyway, once the original is gone). Where a site's disks are comes from its code before anything of it runs (any Flysystem adapter in its lock but the local and memory ones, a disk adapter other than `local` in its configuration), then from its own `quire:about` (Quire 0.3.2 and later) with only its web container started, before its workers. This covers `backups:restore --as`, `--from-server` and `backups:restore-server`; a site restored over itself, or brought back with `site:restore-removed`, keeps them.
- `backups:setup --existing` takes a key that only reads. A machine that restores another server's backups (a drill, a new machine after an incident) no longer needs a key that could change or delete the only copy. Setup notices that its test write is refused and saves the server as "restores only". Its listings and restores open the repository without restic's lock, so they write nothing to the bucket. It makes no backups, so nothing is late and no night fails, and `status` says so. A key that may write works as before.
- The front door's log no longer holds visitors' full IP addresses, neither in visits nor in Caddy's own messages (such as a certificate obtained at a site's first visit): each is cut to its network (/24 for IPv4, /48 for IPv6) as the line is written, and headers that can carry an address (`X-Forwarded-For`, `Forwarded`, `X-Real-Ip`, `Cf-Connecting-Ip`, `True-Client-Ip`) are left out. The log has a set size, 3 files of 10 MB, whatever the machine's Docker defaults are. Lines written before the update keep their addresses until the front door is replaced, which the update does.

### Added

- `site:packages`: a managed site's Quire extensions and themes, from Packagist, added, moved and removed by its owner, as updates are made (worked out on a copy and shown first, built beside, backed up, checked, rolled back by itself, undone with `site:undo`). A package is installed, not enabled. Adding one moves nothing else, and brings no Composer plugin, nothing that stands in for one of the site's packages or Quire's, and no known vulnerability. Quire's own follow the site's updates. Anyone else's needs `--third-party`, is shown with the commit its code is, and never moves in an update after, automatic or not: only `site:packages <site> update <package> --third-party` moves it, and a release of it re-published under the same version stops the site's updates until then. A package is removed only once the site runs neither it nor what would go with it. What was added is recorded in the site's `composer.json`, so a restore or an undo brings the record back with the packages.
- `QUIRE_SERVER_OS_UPDATE_HOUR` (0–23) and `QUIRE_SERVER_REBOOT` (on/off): the hour (UTC) of the machine's updates, and whether it restarts after them when a new kernel needs it. A new install sets 5 and on. A server installed before keeps its machine's own hour and restart until they're set (`settings:set`), so an operator's files stay in charge. `QUIRE_SERVER_OS_UPDATES=off`, which `--no-os-updates` now writes, leaves Docker's updates alone too.

### Changed

- The agent waits for the gate to read a site's scope (YorvoGate 0.3's scope status) instead of sleeping past its scan. A scope the gate refuses stops the operation, with the gate's reason.
- The gate keeps each site's last valid claims across its restarts (a state file on a volume of its own).
- The front door reaches a site by `edge.<domain>.quire.internal`. YorvoGate 0.3 gives a name to the site whose prefix it starts with, so a site whose domain starts with another site's name (the domain `jane-blog.example` next to the site `jane`) had both sites refused. A site keeps its name of earlier releases (`<domain>.quire.internal`) where no other site's prefix covers it, and loses it when a site added later covers it.
- Sites' builders run under YorvoGate 0.3.0's AppArmor profile, its release file as published.
- New sites get Quire `^0.4` unless the server says otherwise (`settings:set QUIRE_SERVER_QUIRE_VERSION=…`); it was `^0.1`. A server that set its own keeps it.
- The installer turns on the machine's automatic updates before the server starts, so its first start already adds Docker's.
- A command cut short because Docker restarted under it says so, as one cut short by the agent's own restart does, rather than ending on Docker's "No such exec instance" alone.
- `site:packages` names what a release asked for needs that the site doesn't have (`quire/analytics 0.4.0 needs quire/core ^0.4 (the site has 0.3.2)`), and says to update the site first, rather than giving Composer's words.

### Upgrading

Nothing to do, unless one site's domain starts with another site's name and a dash (see the first known limit). At its first start, the server adds Docker's updates where the machine's automatic updates are on, and `status` says whether a restart waits. To have it restart by itself after updates: `quire-server settings:set QUIRE_SERVER_REBOOT=on`.

### Known limits

- **A server with a site whose domain starts with another site's name and a dash (`jane-blog.example` next to `jane`) doesn't update from 0.5 in place.** Before anything changes, 0.5's updater checks the sites with 0.6's Docker gate, which refuses the names 0.5 gave them ("quire-link-jane-blog is under scope jane's prefix"): the update stops, and the server runs as it was. Remove one site of the pair first (`site:remove`, which keeps its final backup), update, then bring it back (`site:restore-removed`); or install 0.6 on a new machine and restore the sites there. The same holds for updating to 0.6 again after an undo.
- **If the update to 0.6 rolls back** (by itself, or with `quire-server update --undo`): 0.5's agent, at its start, writes every running site's Compose files again as 0.5 writes them and brings each site up once more (a few seconds offline each), so its front door reaches every site by the name it uses. A site that fails to start is tried again at each start of the agent and named in its log (`quire-server logs agent`). A site whose domain starts with another site's name and a dash (`jane-blog.example` next to `jane`) has only its 0.6 name until then.
- **Undoing the update to 0.5** (`quire-server update --undo`) turns off the automatic updates of every site with a third-party package (`site:packages … --third-party`), and names them with the command that turns each on again: 0.5 doesn't hold those packages where they are, and its updates would move them unreviewed. Don't update those sites by hand either until the server runs 0.6 again.
- **Undoing the update to 0.5 also undoes the settings made since it**, `QUIRE_SERVER_OS_UPDATE_HOUR` and `QUIRE_SERVER_REBOOT` among them: the server's settings come back as they were before the update, and the undo doesn't name what it dropped. The machine keeps what 0.6 wrote for them (its update hour, and restarting by itself after its updates), which 0.5's `status` doesn't show. Once the server runs 0.6 again, the machine's own hour and restart are back until they're set again. To go back to the machine's own while on 0.5: `rm /etc/systemd/system/apt-daily-upgrade.timer.d/quire-server.conf /etc/apt/apt.conf.d/52quire-server-reboot`, then `systemctl daemon-reload`.
- A restored copy on Quire before 0.3.2 whose `quire/analytics` is installed but disabled keeps the original's measurement ID in its database (the restore says so): clear it in its admin before enabling the extension. Quire 0.3.2 removes it.
- A storage adapter of a site's own code that's neither a Flysystem package nor configured as a disk isn't seen by the restore's storage check.

### Deprecated

- The front door's second name for a site, `<domain>.quire.internal`, kept so that an update rolled back to 0.5 still reaches every site: 0.7 removes it. The scope files the agent writes have no `version` until 0.7, because YorvoGate 0.2.2, which a rollback to 0.5 runs, refuses one.

## [0.5.2] - 2026-11-10

The owner's commands: the server's settings, a site's mailer and its own commands, without editing files as root.

### Added

- `quire-server settings` and `settings:set`: the server's settings read and changed without editing `server.env` as root. Secrets are shown only as set or not, and are never taken from the command line. Each value is checked; the server starts again with the new settings, and the ones before are put back if it doesn't start. The operation log records who changed which settings, never their values.
- `quire-server site:mail <site>`: the mailer a site sends with, shown without its password. `--server` gives it the server's, `--set` another (asked for or piped in), `--none` none; the site starts again with it, and is put back if it doesn't start.
- `quire-server site:console <site> <command>`: one of the site's own commands (`bin/console`), run in its web container without questions, recorded in the operation log without its arguments or output.
- `site:add --admin-username=…`: the first admin's username, instead of the email's first part.

### Changed

- Deploy keys are named `<server>:<site>`: the server's name (`QUIRE_SERVER_NAME`, or the machine's host name), where they were `quire-server:<site>@<the agent's container>`. Keys made before keep their name; GitHub shows the title given when adding one.

## [0.5.1] - 2026-11-10

The agent rides out PostgreSQL restarting under it.

### Fixed

- The agent goes on with its round when a step fails, whichever step. Before, three of them (the front door's domains, Git mode sites' polling, the nightly updates) read the registry outside the round's error handling: when PostgreSQL restarted right then ("quire-server up" after the machine's memory changed, an update), the agent stopped, Docker started it again, and the operations it was running were marked failed. Now the step says it failed, and works again at the next round.

## [0.5.0] - 2026-11-09

Quire 0.2.0's sites: server contract 2, backups that say when they lack a stored file, and every way a site's code comes in held to the contract. Also downloads that ride out GitHub's short outages.

### Updating from 0.4.0

`quire-server update` moves a server to 0.5.0, checked by 0.4.0's own updater. There is nothing to do after it, and no site is started again. Two flaws of 0.4.0's updater are dealt with on the way, by 0.5.0's files and its agent:

- 0.4.0 couldn't update to any release with a Docker gate: it stopped at "Checking the sites' scopes with the release's Docker gate failed … yorvogate.yaml: is a directory", and the server ran as it was. 0.5.0's Compose files pass that check.
- 0.4.0's updates removed the key that signs the server's backups, with the release's files (a copy stays in the update's backup of the server). 0.5.0's agent puts it back from there as it starts, before any night needs it: `quire-server logs agent` says so. The public key you kept stays the server's.

Nothing changes for sites on Quire 0.1, which never report an incomplete backup. Once a site is on Quire 0.2.0 (`quire-server site:update <site> --to=0.2.0`, by hand: automatic updates stay on its minor version), a backup of it that lacks some stored files **stops** an update, a take-over and a removal, where 0.4.0 went on (`--skip-backup` still removes a site anyway), and fails the night's backups. Fix what it names (the backup says which files and why), and run it again.

### Added

- **The server keeps server contract 2**, which Quire 0.2.0 and later require (their backups exit with 3 when incomplete, see Changed): this server updates sites to them, where an older one refuses and says to update the server first.
- **Every way a site's code comes in checks the server contract it keeps, not only updates.** Before, only `site:update` refused a Quire release needing a newer server, and only when the release feed listed it. Now `site:add` (with `--quire-version` or not), Git sites (added and each deploy), taking a site over (`adopt`) and adding one from a backup (`restore --as`, bringing back a removed site) refuse it too, in two places:
  - before the build, when the release feed says the locked Quire release needs a newer server: nothing is built;
  - once the new code runs, from its own `quire:about` (code the feed doesn't list, such as a Git site's branch): a new site is undone before it's installed or restored, a site being taken over is put back as it ran, and an update or a deploy is rolled back.

  The message says to update the server first. The `com.quirecms.contract` label isn't used for this: it comes from the site's own `compose.yaml`, which may be out of date.

- **The server records the public key it signs its backups with.** A key file that went missing, or another key in its place, is refused, with how to put the server's own back: no backup is signed with a new key the owner didn't choose, which other servers wouldn't trust. **`quire-server backups:new-key`** starts a new one on purpose, and shows its public key for the servers that restore this one's backups.

### Changed

- **A site's backup that lacks some stored files is no longer taken for a good one.** Quire's `quire:backup` is to exit 3 when it wrote a backup without some stored files (missing, damaged, or on a disk the site no longer declares): until now it exited 0 with a warning, and the server went on. From now on:
  - an update, taking a site over and removing a site stop, since the backup is the way back; the backup is kept, and the message names the files;
  - restoring a backup and undoing an update go on, and say the backup of the site as it is is incomplete;
  - off the server, it's sent all the same, tagged `incomplete`, and the night fails; `backups` marks it, and retention keeps it apart, so incomplete nights never push out the last complete backup;
  - on the server, it's marked (`<kind>-<time>.incomplete` beside it), `backups --local` says so, and a site's newest complete backup is kept as well as its newest, however old.

  Sites on today's Quire never exit 3, so nothing changes for them until a Quire release with this fix.
- **Which stored files an incomplete backup lacks comes from its manifest**, as server contract 2 defines it (each file with why: `missing`, `damaged`, `unknown_disk`), not from what `quire:backup` prints, whose wording is for people. A backup whose manifest says it's incomplete is taken for one even when `quire:backup` exited 0. When the manifest can't be read, the exit code decides, and what `quire:backup` printed is shown instead. What the manifest names is shown without control characters and cut short: it comes from the site.

### Fixed

- **Updating the server to a release with a Docker gate** works. The updater unpacked the release where only it could see it, so Docker made a folder in place of the gate's settings it mounts, and the gate's check of the sites' scopes failed: no server on 0.4.0 could update. It unpacks it in the server's folder now, and the release's gate reads the release's own settings.
- **Updating the server keeps the key that signs its backups** (`signing/`), and the agent's work folder: they were taken for the release's files, backed up with them and removed. The next night made a new key, and servers that trusted this one's backups refused them, with nothing saying why.
- **The installer and `quire-server update` download a release's files for a minute** when GitHub fails for a moment (HTTP 408, 429, 500, 502, 503, 504 or no answer in time): tried 6 more times, 10 s apart, where curl's 3 quick tries gave up after 7 s. GitHub answered 504 for a minute at a time on 2026-11-07, and an install stopped at "Couldn't download release.env". Finding the latest release is tried again the same way, and so is Docker's signing key when the installer installs Docker.
- **Getting a site's files from the skeleton** (`site:add`, an update's plan, `restore --as`) is tried once more, 30 s later, when a download fails on the way (a host's 5xx or 429, a connection cut), as a site's build is since 0.4.0: GitHub answered 504 to every download for a minute at a time on 2026-11-07, and adding a site failed.
- **`quire-server update`, `backups:setup` and `database:upgrade` right after another one** no longer refuse with "An update runs already": the container of the one before, which Docker removes a moment after it ends, was taken for a running one. A running one is still refused, now named ("quire-server database:upgrade runs already").

## [0.4.0] - 2026-11-07

Docker behind a gate, each site on a network link of its own, problems told to the owner, backups that prove where they come from, Quire's code checked against its signed feed, and a server that holds hundreds of sites. Also every Low and Info of the server audit of 2026-10-29.

### Updating from 0.3.1

`quire-server update` moves a server to 0.4.0, checked by 0.3.1's own updater. The first start of 0.4.0's agent then:

- **removes what 0.3.1 ran:** the docker-proxy, its network and the privileged builders. Docker is reached through YorvoGate from then on;
- **moves each site to its link:** each site is started again on its own networks, every container made again (a few seconds offline each, one site after the other), with `restart: unless-stopped` for every service, its own PostgreSQL included.

Then:

- **Run `quire-server up` once.** It sizes PostgreSQL's connections for the machine's memory (`QUIRE_SERVER_DATABASE_CONNECTIONS`): PostgreSQL starts again with them, every site offline a few seconds. Until then it keeps 200, the limit of 0.3.1.
- **Keep the backups' new public key.** With backups off the server set up, the first night makes the server's key for them; `quire-server status` shows its public key. Keep it with the backups' password, somewhere other than the server: another server needs it to restore this one's backups.
- **Backups made by 0.3.1 aren't signed:** restoring one needs `--unsigned` (only for a backup you know comes from your server).
- **Sites that ask for more are refused** when they're next started, updated or deployed, until their files change: a service name with a `-`, a site or project name of exactly 12 hex digits, Docker's or the server's own labels, annotations, a set-user-ID `tmpfs`, memory above 64 GiB, ulimits other than `nofile`, `nproc`, `core` and `stack`. Sites made from Quire's skeleton ask for none of these.
- **Ubuntu 26.04 LTS or a later LTS release** is what the server runs on. A server on another system keeps running, but sites' rootless builders rely on Ubuntu's AppArmor profile, and nothing checks the server there.

### Added

- **Docker behind [YorvoGate](https://github.com/yorvolabs/yorvogate) 0.2.2** (pinned by digest), which reads every request's body before Docker gets it. Each site's Compose runs on a socket of its own, held to what the server allows the site; the agent's own operations go to a trusted socket. Before the gate is replaced (an install, an update), the new gate checks every site's scope (`yorvogate check`).
- **Rootless builders:** each site builds on a BuildKit of its own, as user 1000, not privileged, with no capabilities. `host-setup` loads an AppArmor profile that grants only them a user namespace, at every start of the server.
- **A network link per site** (D-34): its own range of addresses (a /26 per site from `QUIRE_SERVER_SITE_NETWORKS`, `10.72.0.0/16` by default, room for 1,024 sites), shared only with the front door and PostgreSQL. No site reaches another, a site's PostgreSQL role logs in only from its link, and sites trust only the front door as their proxy. The installer refuses a range the machine routes elsewhere and names a free one (`--site-networks=`); `quire-server up` and `update` name a route on it that appeared since.
- **Problems reach the owner** (D-35): failed nightly work (backups, automatic updates, rebuilds, Git deploys), backups that stopped running, certificates missing or not renewed, a disk filling up, memory running out, notifications that couldn't be sent. Each is told once when it starts, weekly while it lasts and once when it's over, by email and to a webhook (HTTPS, signed as GitHub signs its webhooks). `quire-server status` lists them, `--dismiss=<key>` stops one, `quire-server notify:test` sends a test.
- **Backups prove where they come from** (D-36): the server records each snapshot it makes and signs the list of those it keeps with a key of its own (Ed25519). A restore takes only a snapshot this server made, or one another server's signed list vouches for (`--signed-by=ed25519:…`).
- **Backups that survive a stolen `server.env`** (D-37): a bucket with Object Lock and versioning keeps what's deleted; setup and every night prove whether it does, and say so. Each night checks every backup the server made is still there; `quire-server backups:recover --before=<time>` brings the repository back as it was.
- **Quire's code is the code Quire released** (D-38): every build checks each `quire/*` package in the site's `composer.lock` against the commit Quire's signed feed names for its version, and a new site's skeleton against the feed's files.
- **A way back after removing, restoring or undoing:** `quire-server site:restore-removed`, `quire-server backups <site> --local` and `quire-server backups:restore <site> --file=<name>`; each of those operations ends with the command that undoes it.
- **`quire-server database:upgrade`:** the server's PostgreSQL to a newer major (18 to 19) and back, copied beside the old one and checked before the switch; `--check`, `--undo`, `--clean`, `--recover`.
- **`quire-server site:domains`:** a site's domains, or others instead.
- **`quire-server help`** lists the commands by what they're for; `quire-server site:auto-updates`; the installer offers Let's Encrypt's staging certificates (`--staging-certificates`).

### Changed

- **Ubuntu 26.04 LTS and later LTS releases only.** The installer refuses interim releases and other distributions; `--unsupported-os` installs anyway, with a warning.
- **Sites at scale** (D-39, D-40), from two scale tests of 133 and 139 sites on 32 GB:
  - a site's builder runs only while it builds, its cache trimmed to its newest 512 MB after each build;
  - a site's php runs 4 PHP threads, whatever the machine's CPUs; a session idle for 11 minutes ends; a site's role holds at most 16 connections; PostgreSQL's connections follow the machine's memory (200 to 1,000);
  - when memory runs out, the kernel stops a site's container first, PostgreSQL last; a new site isn't built while less than 1.5 GB is free (`QUIRE_SERVER_BUILD_MEMORY_MB`).
- **Failures say what happened and what to do,** not a tool's raw output; the tool's own words go to the operation's log. A long build says every 30 seconds that it still runs.
- **A build that fails for a reason that passes by itself** (a host's 5xx or 429, a connection cut) is tried once more, 30 seconds later.
- **The Compose policy** refuses service names with a `-`, site and project names of 12 hex digits, the server's and Docker's labels, annotations, set-user-ID `tmpfs`, memory above 64 GiB and ulimits other than the gate's; one live site per Compose project.
- **Inputs are held tighter:** domains (punycode, lookalike and mixed scripts, special-use names), Git addresses (no token, no private address unless `QUIRE_SERVER_GIT_PRIVATE_HOSTS` names it, Git held to the address checked, no redirects), branches.
- `no-new-privileges` is written in Docker's own spelling (`no-new-privileges=true`), so Docker 29 no longer warns; the policy still takes every spelling.
- Webhooks are sent over TLS 1.2 or newer, said in the sender.
- Symfony 8.1.11, with the fixes for the twelve advisories published on 2026-11-04.

### Fixed

- **Sites come back after a reboot:** every container of a site gets `restart: unless-stopped`, its own PostgreSQL too, and the server's PostgreSQL reloads its logins without Docker counting it as stopped by hand.
- **`quire-server update --undo`, and the rollback of a failed update, restore the server's registry whole,** in one transaction: an older release's registry over a newer one failed when a newer migration had added a table with a key on an older one (0.4.0's `site_network`), and the server stayed on the newer release. A restore that fails at any point changes nothing.
- A failed add, restore as a new site or adoption no longer leaves its builder, its cache and its gate scope behind.
- A deploy that would delete files edited in the site's folder is refused, naming them.
- Operation logs are scrubbed of secrets also when encoded (base64, JSON), and of passwords in addresses.
- The updater trusts only the records it sealed, with a key the agent doesn't reach; release archives with links or paths outside them are refused.
- The installer builds the server beside and moves it in whole, takes over a lock a cut-short run left, and stops when a release file changed since it was installed.
- The front door says "No site here" over HTTP for a domain it doesn't serve.

### Security

The server audit of 2026-10-29: its Mediums left open in 0.3.1 (M-01 the Docker gate, M-06 the feed's commits, M-08 the sites' links, M-11 the backups' origin, M-13 the backups' protection, M-14 problems told, M-19 a way back, M-20 failures said), and every Low and Info.

## [0.3.1] - 2026-10-30

The fixes for the server audit's Criticals, Highs and most of its Mediums.

### Security

- Programs the agent runs get only the basics of its environment, never the server's settings (C-1).
- Composer runs in a container of its own, with no capabilities, on a network that reaches only the internet (C-3).
- Sites' images are held to `quire-sites/<project>/`; the front door reaches sites by names only Docker's network knows (`<domain>.quire.internal`).
- Each site builds on a BuildKit of its own, pinned by digest.
- A release's intent is written before it's applied, and put back at the agent's start if it was cut short.
- The Compose policy reads nested settings from allow-lists, checked against the real `docker compose config`.
- `SECURITY.md` and `CONTRIBUTING.md`; a release waits for CI on its commit, and its image is scanned.

## [0.3.0] - 2026-10-28

### Added

- A backup becomes a new site: a copy on this server, or a site moved from another server (`backups:restore --as`).
- A whole server from its backups, in one step (`backups:restore-server`).

## [0.2.0] - 2026-10-28

### Added

- The server updates itself (`quire-server update`): checked first, backed up, rolled back by itself, `--undo` within a week.
- Sites update themselves every night (`security`, `all` or `off`), with Quire's signed release feed checked.
- Sites build on Quire's runtime images only when their signature checks out, and are built again when a newer runtime is published.
- Backups off the server: every night, encrypted, kept and checked (restic, on an S3-compatible bucket).

## [0.1.1] - 2026-10-28

### Fixed

- The installer installs releases: cosign may read their files.

## [0.1.0] - 2026-10-28

The first release.

### Added

- The front door (Caddy: a certificate per domain at its first visit), the agent, and adding and removing sites.
- The installer, which adopts sites installed before it.
- Updating sites, rolling back by themselves, and undo.
- Sites deployed from a Git repository.
- Signed releases: images and files checked before installing.

[Unreleased]: https://github.com/quirecms/server/compare/v0.7.2...HEAD
[0.7.2]: https://github.com/quirecms/server/compare/v0.7.1...v0.7.2
[0.7.1]: https://github.com/quirecms/server/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/quirecms/server/compare/v0.6.1...v0.7.0
[0.6.1]: https://github.com/quirecms/server/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/quirecms/server/compare/v0.5.2...v0.6.0
[0.5.2]: https://github.com/quirecms/server/compare/v0.5.1...v0.5.2
[0.5.1]: https://github.com/quirecms/server/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/quirecms/server/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/quirecms/server/compare/v0.3.1...v0.4.0
[0.3.1]: https://github.com/quirecms/server/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/quirecms/server/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/quirecms/server/compare/v0.1.1...v0.2.0
[0.1.1]: https://github.com/quirecms/server/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/quirecms/server/releases/tag/v0.1.0
