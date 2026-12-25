<?php

declare(strict_types=1);

namespace Quire\Server\Update;

use Quire\Server\Site\ServerPaths;
use Quire\Server\Site\SiteName;

/**
 * Works out an update of a site of this server (FolderPlanner, in the site's folder).
 */
final readonly class UpdatePlanner
{
    public function __construct(
        private FolderPlanner $planner,
        private ServerPaths $paths,
    ) {
    }

    /**
     * @param string|null                   $to     A Quire release to move to (e.g. a new minor version); within its composer.json's constraints otherwise
     * @param (\Closure(string): void)|null $output
     * @param list<string>                  $only   Only these packages (and what they need), e.g. those with known vulnerabilities
     */
    public function plan(SiteName $name, ?string $to = null, ?\Closure $output = null, array $only = []): UpdatePlan
    {
        return $this->planner->plan($this->paths->site($name), $name, $to, $output, $only);
    }

    /**
     * Known vulnerabilities in the packages the site runs (its composer.lock).
     *
     * @return array<string, list<array{title: string, cve: ?string, link: ?string, severity: ?string}>>
     */
    public function audit(SiteName $name): array
    {
        return $this->planner->audit($this->paths->site($name), $name);
    }

    /**
     * A hash of the site's composer files, its own packages' too: the plan holds while it's the same.
     */
    public static function siteFiles(string $site): string
    {
        $files = '';

        foreach (['composer.json', 'composer.lock', ...OwnPackages::files($site)] as $file) {
            $files .= $file."\0".hash('sha256', (string) @file_get_contents($site.'/'.$file))."\0";
        }

        return hash('sha256', $files);
    }
}
