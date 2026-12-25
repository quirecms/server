<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Server\Update\QuireLines;

/**
 * Which lines of a site's composer.json are Quire's, and what a move to another release makes of them.
 */
final class QuireLinesTest extends TestCase
{
    /** What every skeleton published before 0.7 requires beside quire/* (quirecms/skeleton, v0.1.0 to v0.6.1) */
    private const array SKELETON = [
        'php' => '>=8.5.11',
        'ext-ctype' => '*',
        'ext-iconv' => '*',
        'doctrine/doctrine-bundle' => '^3.3',
        'doctrine/doctrine-migrations-bundle' => '^4.0',
        'symfony/asset' => '8.1.*',
        'symfony/asset-mapper' => '8.1.*',
        'symfony/console' => '8.1.*',
        'symfony/dotenv' => '8.1.*',
        'symfony/flex' => '^2.12', // "^2" in 0.1
        'symfony/framework-bundle' => '8.1.*',
        'symfony/rate-limiter' => '8.1.*',
        'symfony/runtime' => '8.1.*',
        'symfony/security-bundle' => '8.1.*',
        'symfony/translation' => '8.1.*',
        'symfony/twig-bundle' => '8.1.*',
        'symfony/yaml' => '8.1.*',
    ];

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function skeletons(): iterable
    {
        yield '0.2.0 to 0.6.1' => [self::SKELETON];
        yield '0.1' => [['symfony/flex' => '^2'] + self::SKELETON];
        yield 'raised by Composer after an update' => [['doctrine/doctrine-bundle' => '^3.4.2', 'doctrine/doctrine-migrations-bundle' => '^4.0.1', 'symfony/flex' => '^2.12.1'] + self::SKELETON];
    }

    /**
     * @param array<string, string> $skeleton
     */
    #[DataProvider('skeletons')]
    public function testASiteNamesQuireOnlyFrom07(array $skeleton): void
    {
        $moved = QuireLines::moveTo($this->json([
            'require' => ['quire/admin' => '^0.6', 'quire/core' => '^0.6.1', ...$skeleton],
            'config' => ['allow-plugins' => ['symfony/flex' => true, 'symfony/runtime' => true]],
            'extra' => ['symfony' => ['allow-contrib' => false, 'require' => '8.1.*', 'docker' => true]],
        ]), '0.7.0');
        $json = $this->read($moved['json']);

        self::assertSame(['quire/admin' => '^0.7.0', 'quire/core' => '^0.7.0', 'quire/site' => '^0.7.0'], $json['require']);
        self::assertSame(['quire/admin', 'quire/core', 'quire/site'], $moved['packages']);
        self::assertSame(['symfony' => ['allow-contrib' => false, 'docker' => true]], $json['extra'], 'Flex holds Symfony to nothing.');
        self::assertSame(['allow-plugins' => ['symfony/flex' => true, 'symfony/runtime' => true, 'php-http/discovery' => true]], $json['config']);
        self::assertSame([], QuireLines::own($moved['json']));
    }

    public function testTheLinesTheSiteWroteStay(): void
    {
        $require = [
            'acme/reviews' => '^1.2',
            'doctrine/doctrine-bundle' => '~3.3.0', // changed: held to 3.3
            'php' => '>=8.6',                       // changed
            'quire/core' => '^0.6',
            'symfony/flex' => '^3.0',               // another major version: not a raised "^2.12"
            'symfony/http-client' => '8.1.*',       // added
            'symfony/yaml' => '8.1.4',              // changed
        ];
        $moved = QuireLines::moveTo($this->json(['require' => $require, 'require-dev' => ['quire/testing' => '^0.6', 'phpunit/phpunit' => '^13.0'], 'extra' => ['symfony' => ['require' => '8.1.4']]]), '0.7.0-rc.1');
        $json = $this->read($moved['json']);

        self::assertSame([...$require, 'quire/core' => '^0.7.0-rc.1', 'quire/site' => '^0.7.0-rc.1'], $json['require']);
        self::assertSame(['quire/testing' => '^0.7.0-rc.1', 'phpunit/phpunit' => '^13.0'], $json['require-dev']);
        self::assertSame(['symfony' => ['require' => '8.1.4']], $json['extra']);
        self::assertSame(['quire/core', 'quire/testing', 'quire/site'], $moved['packages']);
        self::assertSame(['acme/reviews ^1.2', 'doctrine/doctrine-bundle ~3.3.0', 'php >=8.6', 'phpunit/phpunit ^13.0', 'symfony/flex ^3.0', 'symfony/http-client 8.1.*', 'symfony/yaml 8.1.4'], QuireLines::own($moved['json']));
    }

    public function testBefore07OnlyQuiresPackagesMove(): void
    {
        $moved = QuireLines::moveTo($this->json(['require' => ['quire/core' => '^0.5', ...self::SKELETON], 'extra' => ['symfony' => ['require' => '8.1.*']]]), '0.6.2');
        $json = $this->read($moved['json']);

        self::assertSame(['quire/core' => '^0.6.2', ...self::SKELETON], $json['require']);
        self::assertSame(['symfony' => ['require' => '8.1.*']], $json['extra']);
        self::assertArrayNotHasKey('config', $json);
        self::assertSame(['quire/core'], $moved['packages']);
    }

    public function testASiteAlreadyOnQuireSiteMovesWithIt(): void
    {
        $moved = QuireLines::moveTo($this->json(['require' => ['quire/core' => '^0.7', 'quire/site' => '^0.7.2']]), '0.8.0');

        self::assertSame(['quire/core' => '^0.8.0', 'quire/site' => '^0.8.0'], $this->read($moved['json'])['require']);
        self::assertSame(['quire/core', 'quire/site'], $moved['packages']);
    }

    public function testTheOwnersAnswerForAPluginStays(): void
    {
        foreach ([true, false, ['symfony/flex' => false]] as $answer) {
            $json = $this->read(QuireLines::moveTo($this->json(['require' => ['quire/core' => '^0.6'], 'config' => ['allow-plugins' => $answer]]), '0.7.0')['json']);
            $config = $json['config'];
            self::assertIsArray($config);

            self::assertSame(\is_array($answer) ? ['symfony/flex' => false, 'php-http/discovery' => true, 'symfony/runtime' => true] : $answer, $config['allow-plugins']);
        }
    }

    public function testEmptyObjectsStayObjects(): void
    {
        $moved = QuireLines::moveTo('{"require": {"quire/core": "^0.6"}, "require-dev": {}, "autoload": {"psr-4": {}}}', '0.7.0');

        self::assertStringContainsString('"require-dev": {}', $moved['json']);
        self::assertStringContainsString('"psr-4": {}', $moved['json']);
    }

    public function testASiteWithoutQuireIsRefused(): void
    {
        $this->expectExceptionMessageIsOrContains('requires no quire/* package');
        QuireLines::moveTo('{"require": {"php": ">=8.5.11"}}', '0.7.0');
    }

    /**
     * @param array<string, mixed> $json
     */
    private function json(array $json): string
    {
        return json_encode($json, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $json): array
    {
        /** @var array<string, mixed> $read */
        $read = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        return $read;
    }
}
