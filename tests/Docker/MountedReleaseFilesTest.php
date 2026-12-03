<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Docker;

use PHPUnit\Framework\TestCase;
use Quire\Server\ServerUpdate\ServerFolder;
use Symfony\Component\Yaml\Yaml;

/**
 * The release's files the server's containers mount (the front door's Caddyfile, the gate's policy,
 * PostgreSQL's logins). An update replaces them with the new release's, and a running container keeps
 * those it was started with: Compose makes it again only when its configuration changes. So each such
 * service carries a label with its files' checksums, which changes with them, and mounts files only: a
 * folder an update replaces is empty in the container that mounted it.
 */
final class MountedReleaseFilesTest extends TestCase
{
    private const string LABEL = 'org.quirecms.server.files';

    public function testEachServiceThatMountsTheReleasesFilesIsMadeAgainWhenTheyChange(): void
    {
        $services = $this->services();
        $checked = [];

        foreach ($services as $name => $service) {
            $files = $this->releaseFiles($service);
            $labels = \is_array($service['labels'] ?? null) ? $service['labels'] : [];

            if ([] === $files) {
                self::assertArrayNotHasKey(self::LABEL, $labels, \sprintf('%s mounts none of the release\'s files.', $name));

                continue;
            }

            foreach ($files as $file) {
                self::assertTrue(is_file($this->root().'/'.$file), \sprintf('%s mounts %s, a file of the release: not a folder, which an update empties in the container.', $name, $file));
            }

            $sums = implode('', array_map(fn (string $file): string => hash_file('sha256', $this->root().'/'.$file).'  '.$file."\n", $files));
            self::assertSame('sha256:'.hash('sha256', $sums), $labels[self::LABEL] ?? null, \sprintf('%s\'s files changed: set its "%s" label to this.', $name, self::LABEL));
            $checked[] = $name;
        }

        self::assertSame(['front', 'gate', 'database'], $checked);
    }

    /**
     * @param array<mixed> $service
     *
     * @return list<string> The release's files a service mounts, from the server's folder, in order
     */
    private function releaseFiles(array $service): array
    {
        $files = [];
        $volumes = \is_array($service['volumes'] ?? null) ? $service['volumes'] : [];

        foreach ($volumes as $volume) {
            if (!\is_string($volume)) {
                continue;
            }

            $relative = match (true) {
                str_starts_with($volume, './') => substr(explode(':', $volume)[0], 2),
                str_starts_with($volume, '${QUIRE_SERVER_ROOT:-/srv/quire}/server/'), str_starts_with($volume, '${QUIRE_SERVER_GATE_CONFIG:-${QUIRE_SERVER_ROOT:-/srv/quire}/server/') => (string) preg_replace('#^.*?/server/([^}:]+).*$#', '$1', $volume),
                default => null,
            };

            if (null === $relative || \in_array(explode('/', $relative)[0], ServerFolder::KEPT, true)) {
                continue;
            }

            $files[] = $relative;
        }

        return $files;
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function services(): array
    {
        $compose = Yaml::parseFile($this->root().'/compose.yaml');
        self::assertIsArray($compose);
        self::assertIsArray($compose['services'] ?? null);
        $services = [];

        foreach ($compose['services'] as $name => $service) {
            self::assertIsArray($service);
            $services[(string) $name] = $service;
        }

        return $services;
    }

    private function root(): string
    {
        return \dirname(__DIR__, 2);
    }
}
