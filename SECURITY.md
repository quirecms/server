# Security policy

Quire Server runs as root and manages Docker: a flaw in it can be a flaw in every site on a server. Please report one privately.

## Reporting a vulnerability

**Please do not report security vulnerabilities through public GitHub issues, discussions or pull requests.**

Report them privately, in either of these ways:

- **Through GitHub:** go to the [Security tab](https://github.com/quirecms/server/security) of this repository, and click **Report a vulnerability**.
- **By email:** write to [security@quirecms.com](mailto:security@quirecms.com).

Describe the issue, with as much of this as you can:

- the version (`quire-server version`) or commit;
- what an attacker needs (e.g. "a Git mode site's repository", "a site's folder", "the network");
- steps to reproduce, or a proof of concept;
- the impact: what an attacker gets.

Only the maintainers can see your report.

## What happens next

- We acknowledge your report within **3 working days**.
- We confirm or rule out the issue, and keep you updated while we work on a fix.
- We aim to release a fix within **90 days** of the report, much sooner for anything that reaches the host or another site.
- Once a fix is released, we publish a security advisory and credit you, unless you prefer to stay anonymous.

## Good-faith research

We don't take legal action against you, or ask anyone else to, for security research that follows these rules:

- Report what you find to us privately first.
- Test on your own installation. On yorvolabs.com and quirecms.com, use only your own accounts and data.
- Access only what you need to show the problem. Don't keep, change or share other people's data.
- Don't degrade the service: no denial-of-service, spam or social engineering.
- Give us reasonable time to fix the issue before you publish, normally 90 days. We'll agree a date with you.

If you're not sure whether something is covered, ask us at [security@quirecms.com](mailto:security@quirecms.com) before you test.

## Supported versions

Security fixes go into the latest release. Servers update themselves with `quire-server update`, which checks a release's signatures before any of it runs (see "Updating the server" in the [README](README.md)).

## Threat model

What Quire Server is built to hold, so you can tell a vulnerability from a limit.

**Who's trusted:** whoever is root on the machine, and the owner who runs `quire-server` (through `sudo`). **Whoever can make code run on the server is trusted as if they were root on it, short of a kernel bug, and the machine is kept patched.** That's a site's code, its extensions and packages, and its Git repository (code, Dockerfile, Compose files). Sites' containers are held apart from the server and from each other (below), but they share the machine's kernel and Docker. So Quire Server is for one owner's sites, or an operator's clients whose code the operator chooses; it isn't for hosting strangers who bring their own code. Quire Server's own releases, checked by their signatures, and Quire's runtime images, checked the same way before every build.

**Who isn't:**

- **A site's code and its Compose files**, above all a Git mode site's repository, which anyone who can push to it controls. A site must not reach the host, the agent, the Docker gate, the server's PostgreSQL beyond its own database, another site's files, secrets, images, database or traffic, or the server's settings. Every site's whole configuration is checked before it's built or started, on the files it names and on what Compose makes of them.
- **What a site hands back:** files copied out of its containers (only plain files are taken), its backups and database dumps (restored as the site's own role, into its own database), its `composer.json` (Composer runs in a container of its own, with no way to the server's networks, over HTTPS only).
- **The network:** the front door serves only registered domains, and a request's Host header must match the name it was encrypted for.
- **Backups off the server:** a backup's list of sites and its deploy keys are checked one by one, and only plain files come back.

**Defended in depth, not by design:**

- Docker is reached only through YorvoGate. A site's Compose runs on a socket of the site's own, scoped to what the server allows the site: a gap in the Compose check (the first layer) meets the gate (the second), which reads what Docker actually receives. A flaw in the gate's checks or its reading of Docker's API, together with a gap in the Compose check, is a flaw in this boundary. The agent's own socket is trusted: whatever reaches it is root on the machine, as the agent is by design. Sites have no route to the gate, and Composer runs where it can't reach it either.
- A site is built by a BuildKit of its own, from an image pinned by digest, rootless: user 1000, not privileged, no capabilities, no host paths. It needs a user namespace, so seccomp and the kernel's masked paths are left to it, and on Ubuntu an AppArmor profile that grants it one (`yorvogate-buildkit-rootless`, loaded by the server's host setup); that widens the kernel's surface for that unprivileged process. A site's Dockerfile runs in BuildKit's sandbox inside it; a flaw in that sandbox gets the builder's user, not root on the machine.
- The server's host setup (`host-setup`, at each start) runs privileged in the machine's root, to load that AppArmor profile with the machine's own tools, and to set the machine's updates for Docker. It runs only the release's scripts, with no network, and nothing a site gives it. It writes exactly these files: `/etc/apparmor.d/yorvogate-buildkit-rootless`, `/etc/apt/apt.conf.d/52quire-server-docker`, `/etc/apt/preferences.d/quire-server-docker`, `/etc/apt/apt.conf.d/52quire-server-reboot` and `/etc/systemd/system/apt-daily-upgrade.timer.d/quire-server.conf`, from two values of `server.env` it checks itself (an hour from 0 to 23, on or off); a test runs it on a fresh Ubuntu and compares the machine before and after.
- **The Docker gate's admin socket** (`/run/quire-gate/admin/admin.sock`: health, readiness and metrics) is the gate's own listener for the machine's monitoring, on the host, with mode 0660 for root and the group of `QUIRE_SERVER_GATE_MONITOR_GID` (59990 unless set). It answers GET only, never Docker's API, names no site, and holds no secret. No site's container mounts it, and no listener lets a person approve a request, so it approves nothing. The gate runs with that group as its own, and root's beside it: it's root already, without capabilities, so the group gives it nothing more. It doesn't protect against a member of that group learning how busy the server is and what the gate refused (counts by reason, not by site), or against a group on the machine that already has the ID: each start's log names the group that has it, and warns when it isn't `gate-monitor`.
- An enabled extension of a site runs with that site's full trust: it's the site's code.
- **Packages an owner adds** (`site:packages`). A third party's runs in the site as its own code does, the same trust as a Git mode site's repository, so it's added only with `--third-party`, which is the line. The server never runs a package's code itself: Composer resolves in its own container, with no scripts and no plugins. A Composer plugin is refused, since the site's build would run it. A new package that replaces or provides one the site has or any `quire/*` name is refused, so it can't pass for Quire's code, whose packages are checked by commit against Quire's signed release feed. For a third party's code, the anchor is the commit its download names, fetched over HTTPS from where Packagist says: a GitHub download usually has no checksum there. A moved tag gives a new commit at the same version: every plan shows it, and an update that would take it for a third party's package stops (Composer takes the new commit even when the version is held), so it changes only when the owner moves it. A hijacked GitHub repository, or a hijacked Packagist entry before the package is added, is out of reach of this check. The operation log names who asked, as `quire-server` passes it from `sudo` (`QUIRE_SERVER_REQUESTED_BY`): a record, not an authentication, since whoever runs it is root on the machine.
- **The agent runs as root in its container**, with only CHOWN, DAC_OVERRIDE and FOWNER, no network listener, and no route from any site: it reads every file it mounts, whatever its mode. That's by design (it acts on Docker through the gate's trusted socket, which is root on the machine anyway); a non-root agent would shrink what an agent taken over reads directly, not what it can make Docker do.
- **The updater trusts only what it sealed.** It holds Docker's own socket, and keeps its records (its backups, a PostgreSQL upgrade's record) where the agent can write too. Each is sealed with a key only the updater reads (`/srv/quire/server`, which the agent doesn't mount): a "backup" the agent planted isn't one `update --undo` takes. Before the first seal, a record without one is taken (one an older release made).
- **Backups off the server** prove where they came from (each server signs the list of its snapshots), and, in a bucket with Object Lock, survive a stolen `server.env`: see the README's "Backups".
- **What sites learn of each other through PostgreSQL** is limited to the names in its catalogue: every database's and session's statistics are closed to them.

**Out of scope:** a kernel exploit from inside a container (containers share the machine's kernel), a flaw in Docker itself, and anyone who is root on the machine or holds `server.env` (it holds the server's secrets and the backups' keys).

**Hosting for others: where this stops holding**. Running clients' sites is within what the server is built for, as long as the code that runs is the operator's choice, runs in the site's containers, and the machine gets its updates (README, "The machine's updates"). Each of these takes a server past that line, and isn't supported:

- **a client who controls a site's build:** push access to a Git mode site's repository, whose Dockerfile runs in the site's builder, and builders run without seccomp (above);
- **a client who controls a site's Compose files**, the same way;
- **code uploaded from a site's admin** (a theme, an extension, a "custom code" field). Quire has none: an admin enables only what's installed;
- **sign-ups by people the operator has no agreement with.**

Not crossings: clients editing content, a client's admin enabling an extension the operator installed (install only what each client may enable), and updates to Quire's released versions.
