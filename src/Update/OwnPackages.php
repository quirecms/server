<?php

declare(strict_types=1);

namespace Quire\Server\Update;

use Composer\Semver\Semver;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A site's own themes and extensions: the packages in its folder that its composer.json has as "path"
 * repositories ("themes/*", "extensions/*", as Quire's makers write them). Composer needs their
 * composer.json files to resolve anything, and each names the Quire it was made with
 * ("quire/core": "^0.6"), which would refuse the next one. An update to another release moves those
 * lines. That lets Composer try; it doesn't show that the theme works with the new Quire.
 *
 * Only in the site's folder: nothing through a link, no absolute path and no "..".
 */
final class OwnPackages
{
    private const string FILE = 'composer.json';

    /**
     * Their composer.json files, relative to the site's folder, by path.
     *
     * @return list<string>
     */
    public static function files(string $folder): array
    {
        $files = [];

        foreach (self::patterns($folder) as $pattern) {
            foreach (self::folders($folder, $pattern) as $package) {
                $file = $package.'/'.self::FILE;

                if (is_file($folder.'/'.$file) && !is_link($folder.'/'.$file)) {
                    $files[$file] = true;
                }
            }
        }

        $files = array_map(strval(...), array_keys($files));
        sort($files);

        return $files;
    }

    /**
     * Copies what Composer needs of them: their composer.json files, and the folders the repositories
     * name (it stops at one that isn't there; an empty one is fine).
     */
    public static function copy(string $from, string $to): void
    {
        $filesystem = new Filesystem();

        foreach (self::patterns($from) as $pattern) {
            // The folder before a "*", or the package's own
            $named = [];

            foreach ($pattern as $segment) {
                if (str_contains($segment, '*')) {
                    break;
                }

                $named[] = $segment;
            }

            if ([] !== $named && [] !== self::folders($from, $named)) {
                $filesystem->mkdir($to.'/'.implode('/', $named), 0o700);
            }
        }

        foreach (self::files($from) as $file) {
            $filesystem->copy($from.'/'.$file, $to.'/'.$file, true);
        }
    }

    /**
     * Moves, in this folder, their quire/* lines that refuse a release to "^<release>". One that takes it
     * already (">=0.6", "^0.6 || ^0.7") stays as its owner wrote it, like everything else in the file.
     *
     * @return array{changes: list<array{path: string, content: string, lines: list<array{package: string, from: string, to: string}>}>, packages: list<string>} The files changed, and the quire/* packages they all need
     */
    public static function moveTo(string $folder, string $release): array
    {
        $changes = [];
        $packages = [];

        foreach (self::files($folder) as $path) {
            $before = (string) file_get_contents($folder.'/'.$path);
            $json = self::decode($before);

            if (!$json instanceof \stdClass) {
                continue; // Composer says what's wrong with it.
            }

            $lines = [];

            foreach (['require', 'require-dev'] as $section) {
                foreach (self::requirements($json, $section) as $package => $constraint) {
                    if (!str_starts_with($package, 'quire/')) {
                        continue;
                    }

                    if ('require' === $section) {
                        $packages[$package] = true;
                    }

                    if (self::refuses($constraint, $release)) {
                        $moved = $json->{$section};
                        \assert($moved instanceof \stdClass);
                        $moved->{$package} = '^'.$release;
                        $lines[$package.' '.$constraint] = ['package' => $package, 'from' => $constraint, 'to' => '^'.$release];
                    }
                }
            }

            if ([] === $lines) {
                continue;
            }

            $content = self::rewritten($before, $json, array_values($lines));
            file_put_contents($folder.'/'.$path, $content);
            $changes[] = ['path' => $path, 'content' => $content, 'lines' => array_values($lines)];
        }

        $packages = array_map(strval(...), array_keys($packages));
        sort($packages);

        return ['changes' => $changes, 'packages' => $packages];
    }

    /**
     * What Composer said they require that can't go along, beside Quire:
     * "acme/old ^1.0 (themes/jane/composer.json)".
     *
     * @return list<string>
     */
    public static function blocking(string $folder, string $said): array
    {
        $blocking = [];

        foreach (self::files($folder) as $path) {
            $json = self::decode((string) file_get_contents($folder.'/'.$path));
            $name = $json->name ?? null;

            if (!$json instanceof \stdClass || !\is_string($name)) {
                continue;
            }

            foreach (self::requirements($json, 'require') as $package => $constraint) {
                // "- jane/jane dev-main requires acme/old ^1.0 -> …", or "jane/jane[dev-main, …] require …"
                if (!str_starts_with($package, 'quire/') && 1 === preg_match('#(?<![\w./-])'.preg_quote($name, '#').'(?: \S+|\[[^\]]*\]) requires? '.preg_quote($package, '#').' #', $said)) {
                    $blocking[] = \sprintf('%s %s (%s)', $package, $constraint, $path);
                }
            }
        }

        return $blocking;
    }

    /**
     * Their names, as their files have them.
     *
     * @return list<string>
     */
    public static function names(string $folder): array
    {
        $names = [];

        foreach (self::files($folder) as $path) {
            $name = self::decode((string) file_get_contents($folder.'/'.$path))->name ?? null;

            if (\is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    private static function refuses(string $constraint, string $release): bool
    {
        try {
            return !Semver::satisfies($release, $constraint);
        } catch (\UnexpectedValueException) {
            return false; // "self.version": not a version Quire's makers wrote
        }
    }

    /**
     * The file with only these lines changed, its owner's formatting kept. (Written again as a whole when
     * the same text stands elsewhere in it too, e.g. in "conflict".).
     *
     * @param list<array{package: string, from: string, to: string}> $lines
     */
    private static function rewritten(string $before, \stdClass $expected, array $lines): string
    {
        $content = $before;

        foreach ($lines as $line) {
            $package = str_replace('/', '\\\\?/', preg_quote($line['package'], '#'));
            $content = (string) preg_replace_callback(
                '#("'.$package.'"\s*:\s*)"'.preg_quote($line['from'], '#').'"#',
                static fn (array $match): string => $match[1].'"'.$line['to'].'"',
                $content,
            );
        }

        // Compared as written: two objects are never the same one
        return json_encode(self::decode($content), \JSON_THROW_ON_ERROR) === json_encode($expected, \JSON_THROW_ON_ERROR)
            ? $content
            : json_encode($expected, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * The "path" repositories of the site's composer.json that stay in its folder, each by its segments.
     *
     * @return list<non-empty-list<string>>
     */
    private static function patterns(string $folder): array
    {
        $json = self::decode((string) @file_get_contents($folder.'/'.self::FILE));
        $repositories = $json->repositories ?? null;
        $patterns = [];

        foreach ($repositories instanceof \stdClass || \is_array($repositories) ? (array) $repositories : [] as $repository) {
            if (!$repository instanceof \stdClass || 'path' !== ($repository->type ?? null) || !\is_string($repository->url ?? null)) {
                continue;
            }

            $segments = explode('/', rtrim((string) preg_replace('#^(?:\./)+#', '', $repository->url), '/'));

            foreach ($segments as $segment) {
                if (1 !== preg_match('/^[A-Za-z0-9._*-]+\z/', $segment) || '.' === $segment || '..' === $segment) {
                    continue 2;
                }
            }

            $patterns[] = $segments;
        }

        return $patterns;
    }

    /**
     * The folders a pattern names, relative to the site's: none through a link.
     *
     * @param list<string> $pattern
     *
     * @return list<string>
     */
    private static function folders(string $folder, array $pattern): array
    {
        $found = [''];

        foreach ($pattern as $segment) {
            $next = [];

            foreach ($found as $parent) {
                $names = [$segment];

                if (str_contains($segment, '*')) {
                    $entries = scandir($folder.'/'.$parent);
                    // As a shell has it: "*" doesn't take hidden ones
                    $names = array_filter(false === $entries ? [] : $entries, static fn (string $entry): bool => fnmatch($segment, $entry, \FNM_PERIOD));
                }

                foreach ($names as $name) {
                    if (is_dir($folder.'/'.$parent.$name) && !is_link($folder.'/'.$parent.$name)) {
                        $next[] = $parent.$name.'/';
                    }
                }
            }

            $found = $next;
        }

        return array_map(static fn (string $path): string => rtrim($path, '/'), $found);
    }

    /**
     * @return array<string, string> Package => constraint
     */
    private static function requirements(\stdClass $json, string $section): array
    {
        $section = $json->{$section} ?? null;
        $lines = [];

        foreach ($section instanceof \stdClass ? get_object_vars($section) : [] as $package => $constraint) {
            if (\is_string($constraint)) {
                $lines[(string) $package] = $constraint;
            }
        }

        return $lines;
    }

    private static function decode(string $content): ?\stdClass
    {
        $json = json_decode($content);

        return $json instanceof \stdClass ? $json : null;
    }
}
