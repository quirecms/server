<?php

declare(strict_types=1);

namespace Quire\Server\ServerUpdate;

use Quire\Server\Notify\Problem;
use Quire\Server\Process\ProcessRunner;
use Quire\Server\Release\Releases;

/**
 * Whether an update of the server runs now, apart from its lock: no operation on a site may start
 * while one does (SiteLock::run).
 *
 * The update holds the server's lock on its connection to PostgreSQL, and a start that makes PostgreSQL
 * again (its image or its files changed) ends that connection, and the lock with it, while the new
 * release's agent starts. Were the update to fail after that, it would put the earlier release back
 * over sites that release's agent had already changed. So the update's own record counts too: the
 * swap.json every updater since 0.6 writes before it stops the agent, and removes once it's over,
 * whichever release's updater it is.
 *
 * The record alone isn't enough: one the machine's stop left behind would hold every site's work
 * until someone acts. So it holds only while the updater runs: Compose's container of the server's
 * "updater" service, of a Quire Server image (a release's, of any version: the release the server is
 * updated from runs it; or this server's own). The record is read first, and Docker asked only when
 * it's there: nothing asks Docker on an ordinary night. When Docker can't be asked, the work waits,
 * and is said to (problems()).
 */
final readonly class ServerSwap
{
    private const string PROJECT = 'quire-server';

    private const string SERVICE = 'updater';

    /** Releases' image (Releases::REPOSITORY) */
    private const string RELEASES = 'ghcr.io/'.Releases::REPOSITORY;

    private const string NONE = 'none';

    private const string UPDATING = 'updating';

    private const string LEFT = 'left';

    private const string UNKNOWN = 'unknown';

    public function __construct(
        private ProcessRunner $runner,
        private string $dockerHost,
        private string $root,
        /** The agent's own image: its repository is the updater's too, when it's built from a checkout */
        private string $image,
    ) {
    }

    public function running(): bool
    {
        $state = $this->state();

        return self::UPDATING === $state || self::UNKNOWN === $state;
    }

    /**
     * @return list<Problem> An update's record with no updater running, or one Docker can't be asked about
     */
    public function problems(): array
    {
        return match ($this->state()) {
            self::LEFT => [new Problem('server.update.cut-short', 'An update of the server was cut short (the machine stopped in the middle).', '"quire-server update --undo" puts it back as it was.')],
            self::UNKNOWN => [new Problem('server.update.unknown', 'An update of the server has its record, and Docker can\'t be asked whether it still runs: no operation on a site starts meanwhile.', '"quire-server ps" says whether Docker and its gate run. Once the update is over, or "quire-server update --undo" has put back one cut short, sites\' operations start again.')],
            default => [],
        };
    }

    private function state(): string
    {
        if (!file_exists($this->root.'/backups/server/swap.json')) {
            return self::NONE;
        }

        $env = ['DOCKER_HOST' => $this->dockerHost];
        $listed = $this->runner->run(['docker', 'ps', '--quiet', '--filter', 'label=com.docker.compose.project='.self::PROJECT, '--filter', 'label=com.docker.compose.service='.self::SERVICE], $env, timeout: 30);

        if (!$listed->successful()) {
            return self::UNKNOWN;
        }

        $ids = array_values(array_filter(array_map(trim(...), explode("\n", $listed->output)), static fn (string $id): bool => '' !== $id));

        if ([] === $ids) {
            return self::LEFT;
        }

        // Each one's image as it was made with: Docker's list says the image's ID instead, for one made
        // by its digest
        $inspected = $this->runner->run(['docker', 'inspect', '--format', '{{.Config.Image}}', ...$ids], $env, timeout: 30);

        if (!$inspected->successful()) {
            return self::UNKNOWN;
        }

        foreach (explode("\n", trim($inspected->output)) as $image) {
            if ('' !== trim($image) && \in_array($this->repository($image), [self::RELEASES, $this->repository($this->image)], true)) {
                return self::UPDATING;
            }
        }

        return self::LEFT;
    }

    /**
     * An image reference without its digest and tag: "ghcr.io/quirecms/server@sha256:…" and
     * "ghcr.io/quirecms/server:0.7.1" are "ghcr.io/quirecms/server". A registry's port isn't a tag.
     */
    private function repository(string $image): string
    {
        $name = explode('@', trim($image), 2)[0];
        $colon = strrpos($name, ':');

        return false !== $colon && !str_contains(substr($name, $colon), '/') ? substr($name, 0, $colon) : $name;
    }
}
