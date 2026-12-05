<?php

declare(strict_types=1);

namespace Quire\Server\ServerUpdate;

use Quire\Server\Release\Releases;

/**
 * Whether the server runs its release's files, as the host found it for "quire-server status"
 * (bin/release-drift.sh: the agent doesn't see the server's folder). A release's file edited by
 * hand keeps its container's label, so Compose doesn't make the container again and it keeps the
 * old file; a container with another label than the server's files give it started from other files.
 *
 * Only text comes from the host: lines "changed <path>" and "stale <service>". Anything else, or
 * a name that isn't a plain path or service, is left out rather than shown.
 */
final readonly class ReleaseDrift
{
    private const int MOST_FILES = 10;

    private const array SERVICES = ['front' => 'The front door', 'gate' => 'The Docker gate', 'database' => 'PostgreSQL'];

    /**
     * @param list<string> $changed
     * @param list<string> $stale
     */
    private function __construct(public array $changed, public array $stale)
    {
    }

    public static function fromHost(string $lines): self
    {
        $changed = [];
        $stale = [];

        foreach (\array_slice(explode("\n", $lines), 0, 40) as $line) {
            if (1 === preg_match('#^changed ([A-Za-z0-9._/-]{1,200})\z#', $line, $match) && !str_contains($match[1], '..')) {
                $changed[] = $match[1];
            } elseif (1 === preg_match('/^stale ([a-z]+)\z/', $line, $match) && isset(self::SERVICES[$match[1]])) {
                $stale[] = $match[1];
            }
        }

        return new self(array_values(array_unique($changed)), array_values(array_unique($stale)));
    }

    /**
     * @return list<array{summary: string, advice: string}>
     */
    public function problems(string $version): array
    {
        $problems = [];

        if ([] !== $this->changed) {
            $shown = \array_slice($this->changed, 0, self::MOST_FILES);
            $more = \count($this->changed) - \count($shown);
            $problems[] = [
                'summary' => \sprintf('The server\'s files differ from its release\'s: %s%s', implode(', ', $shown), $more > 0 ? \sprintf(' and %d more', $more) : ''),
                // No command puts a release's file back (an update to the version it runs does
                // nothing; install.sh refuses changed files): where the release's own copy is
                'advice' => 'Edited by hand? Put '.(1 === \count($this->changed) ? 'it' : 'them').' back as '.(1 === preg_match('/^\d+\.\d+\.\d+(-rc\.\d+)?\z/', $version)
                    ? \sprintf('the release has %s: %s', 1 === \count($this->changed) ? 'it' : 'them', \sprintf(1 === \count($this->changed) ? 'https://github.com/%s/blob/v%s/%s' : 'https://github.com/%s/tree/v%s', Releases::REPOSITORY, $version, $this->changed[0]))
                    : 'the checkout it was installed from has '.(1 === \count($this->changed) ? 'it' : 'them')).'. Then status names a container still reading the old copy, to be made again.',
            ];
        }

        foreach ($this->stale as $service) {
            $problems[] = [
                'summary' => \sprintf('%s runs with other files than the server\'s', self::SERVICES[$service]),
                // A container's start mounts each file by its path again: a restart reads them too
                'advice' => \sprintf('"quire-server up --force-recreate %s" makes it again with them (it reads them anyway from its next start: a restart, the machine\'s).', $service),
            ];
        }

        return $problems;
    }
}
