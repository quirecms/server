<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Server\Update\OwnPackages;
use Quire\Server\Update\UpdatePlanner;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A site's own themes and extensions, in its folder: which files they are, and their quire/* lines.
 */
final class OwnPackagesTest extends TestCase
{
    private string $root;
    private string $site;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-own-'.bin2hex(random_bytes(6));
        $this->site = $this->root.'/site';
        $this->write('site/composer.json', '{"repositories": {"themes": {"type": "path", "url": "themes/*"}, "one": {"type": "path", "url": "./packages/one/"}}}');
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testTheirFiles(): void
    {
        $this->write('site/themes/jane/composer.json', '{}');
        $this->write('site/themes/jane/vendor/acme/composer.json', '{}');
        $this->write('site/themes/.hidden/composer.json', '{}');
        $this->write('site/themes/plain/readme.md', '');
        $this->write('site/packages/one/composer.json', '{}');
        $this->write('site/packages/two/composer.json', '{}');

        self::assertSame(['packages/one/composer.json', 'themes/jane/composer.json'], OwnPackages::files($this->site));
    }

    public function testNothingOutsideTheSite(): void
    {
        $this->write('outside/theme/composer.json', '{"require": {"quire/core": "^0.6"}}');
        $this->write('site/themes/linked-file/readme.md', '');
        symlink($this->root.'/outside/theme/composer.json', $this->site.'/themes/linked-file/composer.json');
        symlink($this->root.'/outside/theme', $this->site.'/themes/linked');
        symlink($this->root.'/outside', $this->site.'/extensions');

        foreach (['themes/*', 'extensions/*', 'extensions/theme', '../outside/*', 'themes/../../outside/*', $this->root.'/outside/*', '~/theme', '$HOME/theme', ''] as $url) {
            $this->write('site/composer.json', json_encode(['repositories' => [['type' => 'path', 'url' => $url]]], \JSON_THROW_ON_ERROR));
            self::assertSame([], OwnPackages::files($this->site), $url);
            OwnPackages::copy($this->site, $this->root.'/copy');
            self::assertSame([], OwnPackages::moveTo($this->site, '0.7.0')['changes'], $url);
        }

        self::assertFileDoesNotExist($this->root.'/copy/extensions');
        self::assertSame('{"require": {"quire/core": "^0.6"}}', file_get_contents($this->root.'/outside/theme/composer.json'));
    }

    public function testACopyHasTheirComposerFilesOnlyAndTheFoldersTheRepositoriesName(): void
    {
        $this->write('site/themes/jane/composer.json', '{"name": "jane/jane"}');
        $this->write('site/themes/jane/templates/base.html.twig', 'x');
        new Filesystem()->mkdir($this->site.'/packages/one');
        OwnPackages::copy($this->site, $this->root.'/copy');

        self::assertSame('{"name": "jane/jane"}', file_get_contents($this->root.'/copy/themes/jane/composer.json'));
        self::assertDirectoryDoesNotExist($this->root.'/copy/themes/jane/templates');
        self::assertDirectoryExists($this->root.'/copy/packages/one');
    }

    #[DataProvider('constraints')]
    public function testOnlyALineThatRefusesTheReleaseMoves(string $constraint, string $release, bool $moves): void
    {
        $this->write('site/themes/jane/composer.json', json_encode(['require' => ['quire/core' => $constraint]], \JSON_THROW_ON_ERROR));
        $moved = OwnPackages::moveTo($this->site, $release);

        self::assertSame($moves ? [['package' => 'quire/core', 'from' => $constraint, 'to' => '^'.$release]] : [], $moved['changes'][0]['lines'] ?? []);
        self::assertSame(['quire/core'], $moved['packages']);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function constraints(): iterable
    {
        yield 'as the makers write it' => ['^0.6', '0.7.0', true];
        yield 'to a candidate' => ['^0.6', '0.7.0-rc.1', true];
        yield 'a branch' => ['0.6.x-dev', '0.7.0', true];
        yield 'the same minor' => ['^0.6', '0.6.2', false];
        yield 'any later one' => ['>=0.6', '0.7.0', false];
        yield 'both' => ['^0.6 || ^0.7', '0.7.0', false];
        yield 'both, a candidate' => ['^0.6 || ^0.7', '0.7.0-rc.1', false];
        yield 'anything' => ['*@dev', '0.7.0', false];
        yield 'not a version' => ['self.version', '0.7.0', false];
    }

    public function testNothingElseInTheFileChanges(): void
    {
        $file = "{\n  \"name\": \"jane/jane\",\n  \"require\": {\"php\": \">=8.5\", \"quire\\/core\" : \"^0.6\", \"acme/old\": \"^0.6\"},\n\t\"require-dev\": {\"quire/testing\": \"^0.6\"},\n  \"extra\": {}, \"suggest\": {\"é\": \"\\u00e9\"}\n}";
        $this->write('site/themes/jane/composer.json', $file);
        $moved = OwnPackages::moveTo($this->site, '0.7.0');
        $expected = str_replace(['"quire\\/core" : "^0.6"', '"quire/testing": "^0.6"'], ['"quire\\/core" : "^0.7.0"', '"quire/testing": "^0.7.0"'], $file);

        self::assertSame($expected, file_get_contents($this->site.'/themes/jane/composer.json'));
        self::assertSame($expected, $moved['changes'][0]['content']);
        self::assertSame(['quire/core'], $moved['packages'], 'Composer doesn\'t install what only developing it needs.');
    }

    public function testTheSameTextElsewhereInTheFileStays(): void
    {
        $this->write('site/themes/jane/composer.json', '{"require": {"quire/core": "^0.6"}, "conflict": {"quire/core": "^0.6"}, "extra": {}}');
        OwnPackages::moveTo($this->site, '0.7.0');

        self::assertEquals(json_decode('{"require": {"quire/core": "^0.7.0"}, "conflict": {"quire/core": "^0.6"}, "extra": {}}'), json_decode((string) file_get_contents($this->site.'/themes/jane/composer.json')));
    }

    public function testAPlanDoesntHoldOnceOneOfThemChanged(): void
    {
        $this->write('site/composer.lock', '{}');
        $this->write('site/themes/jane/composer.json', '{}');
        $before = UpdatePlanner::siteFiles($this->site);
        $this->write('site/themes/jane/composer.json', '{"require": {}}');
        $edited = UpdatePlanner::siteFiles($this->site);
        $this->write('site/themes/another/composer.json', '{}');

        self::assertCount(3, array_unique([$before, $edited, UpdatePlanner::siteFiles($this->site)]));
    }

    private function write(string $path, string $content): void
    {
        new Filesystem()->dumpFile($this->root.'/'.$path, $content);
    }
}
