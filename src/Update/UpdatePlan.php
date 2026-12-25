<?php

declare(strict_types=1);

namespace Quire\Server\Update;

use Quire\Server\Site\SiteName;

/**
 * What updating a site would change, worked out before anything changes: its packages, the skeleton's
 * files, the known vulnerabilities before and after. It holds its own folder (the new composer files,
 * the new skeleton), until it's applied or discarded.
 */
final readonly class UpdatePlan
{
    /**
     * @param list<array{package: string, from: ?string, to: ?string}>                                                  $packages
     * @param list<array{path: string, action: string}>                                                                 $skeletonFiles
     * @param array<string, list<array{title: string, cve: ?string, link: ?string, severity: ?string}>>                 $advisoriesBefore
     * @param array<string, list<array{title: string, cve: ?string, link: ?string, severity: ?string}>>                 $advisoriesAfter
     * @param string                                                                                                    $siteFiles        A hash of the site's composer files when planned: it must not change before it's applied
     * @param list<array{path: string, content: string, lines: list<array{package: string, from: string, to: string}>}> $own              The site's own themes' and extensions' composer.json files it changes: their quire/* lines, moved to the new release
     * @param array<string, string>                                                                                     $held             Third-party packages kept at their versions: "site:packages" moves them
     * @param string                                                                                                    $operation        What the operation log calls it
     * @param array<string, bool|float|int|string|null>|null                                                            $details          What the operation log records of it (null: an update's, its Quire versions and how many packages)
     */
    public function __construct(
        public SiteName $site,
        public string $workspace,
        public Lock $from,
        public Lock $to,
        public string $composerJson,
        public array $packages,
        public array $skeletonFiles,
        public ?string $skeletonTarget,
        public bool $skeletonBaseKnown,
        public array $advisoriesBefore,
        public array $advisoriesAfter,
        public string $siteFiles,
        public array $held = [],
        public string $operation = 'site.update',
        public ?array $details = null,
        public array $own = [],
    ) {
    }

    public function changesAnything(): bool
    {
        // Other code at the same version is a change too (a tag moved): taken only when a person says so
        return [] !== $this->packages || [] !== $this->appliedSkeletonFiles() || [] !== $this->republished();
    }

    /**
     * @return list<array{path: string, action: string}>
     */
    public function conflicts(): array
    {
        return array_values(array_filter($this->skeletonFiles, static fn (array $change): bool => SkeletonFiles::CONFLICT === $change['action']));
    }

    /**
     * @return list<array{path: string, action: string}>
     */
    public function appliedSkeletonFiles(): array
    {
        return array_values(array_filter($this->skeletonFiles, static fn (array $change): bool => SkeletonFiles::CONFLICT !== $change['action']));
    }

    /**
     * @return list<array{package: string, version: string, from: ?string, to: ?string}> Packages at the same version as other code (a moved tag)
     */
    public function republished(): array
    {
        return $this->from->republished($this->to);
    }

    public function quireFrom(): ?string
    {
        return $this->from->quire();
    }

    public function quireTo(): ?string
    {
        return $this->to->quire();
    }

    /**
     * @return array<string, list<array{title: string, cve: ?string, link: ?string, severity: ?string}>> Advisories the update fixes
     */
    public function fixedAdvisories(): array
    {
        return array_diff_key($this->advisoriesBefore, $this->advisoriesAfter);
    }

    public function discard(): void
    {
        new \Symfony\Component\Filesystem\Filesystem()->remove($this->workspace);
    }
}
