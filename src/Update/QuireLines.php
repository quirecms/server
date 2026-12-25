<?php

declare(strict_types=1);

namespace Quire\Server\Update;

/**
 * The lines Quire wrote in a site's composer.json, moved to another release of Quire: its own packages,
 * and what its skeleton required beside them until 0.7 (Symfony, Doctrine's bundles, PHP…). From 0.7,
 * "quire/site" requires those, so a site names Quire only and an update of Quire moves them all. Left in
 * a site's file, "symfony/yaml: 8.1.*" would refuse every Quire that runs on a newer Symfony, for a line
 * its owner never wrote.
 *
 * A line the site added or changed is its own, and stays. One Composer raised after an update
 * ("bump-after-update", in the skeleton's composer.json: ^3.3 to ^3.4.2) is still Quire's.
 */
final class QuireLines
{
    /** What a site of Quire's skeleton runs on, from SINCE */
    public const string PACKAGE = 'quire/site';

    /** The first release with it, its candidates included ("dev" sorts before "rc") */
    private const string SINCE = '0.7.0-dev';

    /**
     * What the skeletons before SINCE required beside Quire's packages: every form a release wrote.
     * It never grows: later skeletons require quire/* only.
     */
    public const array WRITTEN = [
        'php' => ['>=8.5.11'],
        'ext-ctype' => ['*'],
        'ext-iconv' => ['*'],
        'doctrine/doctrine-bundle' => ['^3.3'],
        'doctrine/doctrine-migrations-bundle' => ['^4.0'],
        'symfony/asset' => ['8.1.*'],
        'symfony/asset-mapper' => ['8.1.*'],
        'symfony/console' => ['8.1.*'],
        'symfony/dotenv' => ['8.1.*'],
        'symfony/flex' => ['^2', '^2.12'],
        'symfony/framework-bundle' => ['8.1.*'],
        'symfony/rate-limiter' => ['8.1.*'],
        'symfony/runtime' => ['8.1.*'],
        'symfony/security-bundle' => ['8.1.*'],
        'symfony/translation' => ['8.1.*'],
        'symfony/twig-bundle' => ['8.1.*'],
        'symfony/yaml' => ['8.1.*'],
    ];

    /** extra.symfony.require, as they wrote it: Symfony Flex holds every Symfony package to it */
    public const string SYMFONY = '8.1.*';

    /** The Composer plugins a site's build runs: one its composer.json doesn't name would stop the build */
    public const array PLUGINS = ['php-http/discovery', 'symfony/flex', 'symfony/runtime'];

    /**
     * A composer.json moved to a release: "^<release>" for each quire/* package it requires, and, from
     * SINCE, "quire/site" instead of the lines above. Changed nowhere else (its objects stay objects).
     *
     * @return array{json: string, packages: list<string>} The packages to take at exactly that release
     */
    public static function moveTo(string $composerJson, string $release): array
    {
        $json = self::decode($composerJson);
        $packages = [];

        foreach (['require', 'require-dev'] as $section) {
            $lines = self::lines($json, $section);

            foreach (array_keys($lines) as $package) {
                if (str_starts_with($package, 'quire/')) {
                    $lines[$package] = '^'.$release;
                    $packages[] = $package;
                }
            }

            if ([] !== $lines) {
                $json->{$section} = (object) $lines;
            }
        }

        if ([] === $packages) {
            throw new \DomainException('The site requires no quire/* package.');
        }

        if (version_compare($release, self::SINCE, '>=')) {
            self::requireSite($json, $release);
            $packages[] = self::PACKAGE;
        }

        return ['json' => self::encode($json), 'packages' => array_values(array_unique($packages))];
    }

    /**
     * What a site requires that Quire didn't write: "acme/reviews ^1.2", by name.
     *
     * @return list<string>
     */
    public static function own(string $composerJson): array
    {
        $json = self::decode($composerJson);
        $own = [];

        foreach (['require', 'require-dev'] as $section) {
            foreach (self::lines($json, $section) as $package => $constraint) {
                if (!str_starts_with($package, 'quire/') && !self::wrote($package, $constraint)) {
                    $own[] = $package.' '.$constraint;
                }
            }
        }

        sort($own);

        return $own;
    }

    /**
     * Whether a requirement is as a skeleton wrote it, or as Composer raised that since: "^" on the same
     * major version, from a higher one.
     */
    public static function wrote(string $package, string $constraint): bool
    {
        foreach (self::WRITTEN[$package] ?? [] as $written) {
            if ($written === $constraint) {
                return true;
            }

            if (1 === preg_match('/^\^(\d+)(?:\.\d+){0,2}\z/', $written, $from)
                && 1 === preg_match('/^\^(\d+)(?:\.\d+){1,3}\z/', $constraint, $to)
                && $from[1] === $to[1]
                && version_compare(substr($constraint, 1), substr($written, 1), '>=')) {
                return true;
            }
        }

        return false;
    }

    private static function requireSite(\stdClass $json, string $release): void
    {
        $require = new \stdClass();

        foreach (self::lines($json, 'require') as $package => $constraint) {
            if (!self::wrote($package, $constraint)) {
                $require->{$package} = $constraint;
            }
        }

        $require->{self::PACKAGE} = '^'.$release;
        $json->require = $require;

        $extra = $json->extra ?? null;
        $symfony = $extra instanceof \stdClass ? ($extra->symfony ?? null) : null;

        if ($symfony instanceof \stdClass && self::SYMFONY === ($symfony->require ?? null)) {
            unset($symfony->require);
        }

        $config = $json->config ?? null;
        $config = $config instanceof \stdClass ? $config : new \stdClass();
        $plugins = $config->{'allow-plugins'} ?? new \stdClass();

        // "true" or "false" for every plugin is the owner's own answer, as is one for a plugin.
        if ($plugins instanceof \stdClass) {
            foreach (self::PLUGINS as $plugin) {
                $plugins->{$plugin} ??= true;
            }

            $config->{'allow-plugins'} = $plugins;
            $json->config = $config;
        }
    }

    /**
     * @return array<string, string> Package => constraint
     */
    private static function lines(\stdClass $json, string $section): array
    {
        $lines = [];
        $section = $json->{$section} ?? null;

        foreach ($section instanceof \stdClass ? get_object_vars($section) : [] as $package => $constraint) {
            if (\is_string($constraint)) {
                $lines[(string) $package] = $constraint;
            }
        }

        return $lines;
    }

    private static function decode(string $composerJson): \stdClass
    {
        try {
            $json = json_decode($composerJson, false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('The site\'s composer.json isn\'t JSON.', $e->getCode(), previous: $e);
        }

        return $json instanceof \stdClass ? $json : throw new \RuntimeException('The site\'s composer.json isn\'t an object.');
    }

    private static function encode(\stdClass $json): string
    {
        return json_encode($json, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
    }
}
