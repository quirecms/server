<?php

declare(strict_types=1);

namespace Quire\Server\Update;

/**
 * What a package whose code is new to a site (added, or at another version) may not be, read from the
 * lock Composer wrote: a Composer plugin (the site's build would run it); a stand-in for a package the
 * site has or for any of Quire's, by "replace" or "provide" (it would pass for it, past the feed's
 * check by name, which is a check of what's in the lock); or, when it isn't Quire's, other than a
 * download over HTTPS naming its commit, which is what its code is known by.
 */
final class PackageChecks
{
    /**
     * @param list<string> $require  What the site's composer.json requires, by name
     * @param list<string> $packages Those whose code is new, by name
     *
     * @return list<string> Why each is refused; none when they may be
     */
    public static function refusals(Lock $from, Lock $to, array $require, array $packages): array
    {
        $has = array_fill_keys([...array_keys($from->versions), ...$require], true);
        $refused = [];

        foreach ($packages as $package) {
            $details = $to->details[$package] ?? null;

            if (null === $details) {
                $refused[] = \sprintf('%s isn\'t in the lock Composer wrote', $package);

                continue;
            }

            if ('composer-plugin' === $details['type']) {
                $refused[] = \sprintf('%s is a Composer plugin (its code would run in every build of the site)', $package);
            }

            foreach (['replace' => 'replaces', 'provide' => 'provides'] as $link => $verb) {
                $names = array_values(array_filter($details[$link], static fn (string $name): bool => $name !== $package && (isset($has[$name]) || str_starts_with($name, 'quire/'))));

                if ([] !== $names) {
                    $refused[] = \sprintf('%s %s %s (it would stand in for %s)', $package, $verb, implode(', ', $names), 1 === \count($names) ? 'it' : 'them');
                }
            }

            if (str_starts_with($package, 'quire/')) {
                continue; // Checked against Quire's signed release feed when the site is built
            }

            if (null === $details['dist']['url'] || 1 !== preg_match('#^https://#', $details['dist']['url'])) {
                $refused[] = \sprintf('%s isn\'t a download over HTTPS', $package);
            } elseif (null === $details['dist']['reference']) {
                $refused[] = \sprintf('%s\'s download names no commit, which is what its code is known by', $package);
            }
        }

        return $refused;
    }

    /**
     * A package held where it is that the new lock has as other code at its version: its release
     * was re-published (a tag moved), and nobody has looked at that code.
     *
     * @param array<string, string> $held Package => version
     *
     * @return list<string> Why the plan is refused; none when it may be made
     */
    public static function republishedHeld(Lock $from, Lock $to, array $held): array
    {
        $refused = [];

        foreach ($from->republished($to) as $change) {
            if (isset($held[$change['package']])) {
                $refused[] = \sprintf('%s %s was re-published as other code (commit %s, was %s): a third party\'s release changed under its version, so nothing moves until you look at it ("site:packages <site> update %s --third-party" shows it)', $change['package'], $change['version'], $change['to'] ?? '?', $change['from'] ?? '?', $change['package']);
            }
        }

        return $refused;
    }

    /**
     * The known vulnerabilities an update would bring: those after it that the site doesn't have.
     *
     * @param array<string, list<array{title: string, cve: ?string, link: ?string, severity: ?string}>> $before
     * @param array<string, list<array{title: string, cve: ?string, link: ?string, severity: ?string}>> $after
     *
     * @return list<string> "acme/reviews: Its title (CVE-…)"
     */
    public static function newAdvisories(array $before, array $after): array
    {
        $new = [];

        foreach ($after as $package => $advisories) {
            $known = array_column($before[$package] ?? [], 'title');

            foreach ($advisories as $advisory) {
                if (!\in_array($advisory['title'], $known, true)) {
                    $new[] = \sprintf('%s: %s%s', $package, $advisory['title'], null === $advisory['cve'] ? '' : ' ('.$advisory['cve'].')');
                }
            }
        }

        return $new;
    }
}
