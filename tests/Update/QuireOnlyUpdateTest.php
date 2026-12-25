<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Update;

use PHPUnit\Framework\TestCase;
use Quire\Server\Docker\SkeletonInstaller;
use Quire\Server\Process\ProcessResult;
use Quire\Server\Process\ProcessRunner;
use Quire\Server\Process\SymfonyProcessRunner;
use Quire\Server\Site\ServerPaths;
use Quire\Server\Site\SiteName;
use Quire\Server\Tests\ScriptedRunner;
use Quire\Server\Update\Composer;
use Quire\Server\Update\Lock;
use Quire\Server\Update\UpdatePlan;
use Quire\Server\Update\UpdatePlanner;
use Symfony\Component\Filesystem\Filesystem;

/**
 * "Update Quire" is all an owner does: a site made by an earlier release moves to one that runs on a
 * newer Symfony, by Composer itself (offline, from a package repository in files whose packages stand in
 * for Quire's and Symfony's). Only the skeleton's download and the advisories' report are scripted.
 */
final class QuireOnlyUpdateTest extends TestCase
{
    private string $root;
    private ServerPaths $paths;
    private SiteName $name;

    /** @var array<string, list<string>> Package => the versions known as vulnerable */
    private array $vulnerable = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-only-'.bin2hex(random_bytes(6));
        $this->paths = new ServerPaths($this->root.'/server');
        $this->name = new SiteName('jane');
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testASiteOfAnEarlierReleaseMovesToANewerSymfony(): void
    {
        $this->site(['symfony/yaml' => '8.1.*', 'doctrine/doctrine-bundle' => '^3.3']);
        $plan = $this->plan();

        self::assertSame('0.7.0', $plan->quireTo());
        self::assertSame('8.2.2', $plan->to->versions['symfony/yaml']);
        self::assertSame(['quire/core' => '^0.7.0', 'quire/site' => '^0.7.0'], $this->required($plan));
        self::assertArrayHasKey('quire/site', $plan->to->versions);
    }

    public function testSoDoesOneUpdatedBefore(): void
    {
        // Composer raised these itself (bump-after-update): still not its owner's
        $this->site(['symfony/yaml' => '8.1.*', 'doctrine/doctrine-bundle' => '^3.4.2'], ['bump-after-update' => true]);
        $plan = $this->plan();

        self::assertSame('8.2.2', $plan->to->versions['symfony/yaml']);
        self::assertSame(['quire/core' => '^0.7.0', 'quire/site' => '^0.7.0'], $this->required($plan));
    }

    public function testAPackageTheOwnerAddedIsNamedWhenItCantGoAlong(): void
    {
        $this->site(['symfony/yaml' => '8.1.*', 'acme/old' => '^1.0']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageIsOrContains('Quire 0.7.0 doesn\'t go together with what the site requires itself, beside Quire: acme/old ^1.0. Take a version of it made for this Quire, or remove it, then update again.');
        $this->plan();
    }

    public function testAFlawWithoutAFixDoesntHoldQuireBack(): void
    {
        // Every version of Twig is vulnerable: the site has the flaw already, and Quire's update goes on.
        $this->vulnerable = ['twig/twig' => ['3.31.1', '3.32.1']];
        $this->site(['symfony/yaml' => '8.1.*']);
        $plan = $this->plan();

        self::assertSame('0.7.0', $plan->quireTo());
        self::assertSame(['twig/twig'], array_keys($plan->advisoriesAfter), 'Shown as still affected.');
        self::assertStringNotContainsString('"policy"', $plan->composerJson, 'What let it through isn\'t left in the site.');
    }

    public function testAnUpdateThatWouldBringANewFlawIsRefused(): void
    {
        $this->vulnerable = ['symfony/yaml' => ['8.2.2']];
        $this->site(['symfony/yaml' => '8.1.*']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageIsOrContains('It would bring a known vulnerability the site doesn\'t have: a package it needs has no version without one yet.');
        $this->plan();
    }

    public function testNorIsOneWhenTheSiteHasAnotherFlaw(): void
    {
        $this->vulnerable = ['symfony/yaml' => ['8.2.2'], 'twig/twig' => ['3.31.1', '3.32.1']];
        $this->site(['symfony/yaml' => '8.1.*']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageIsOrContains('It would bring a known vulnerability the site doesn\'t have');
        $this->plan();
    }

    public function testBesideAFlawWithoutAFixASafeVersionIsStillPreferred(): void
    {
        // Twig's flaw has no fix, and the newest Doctrine bundle has one the site lacks: an older one is safe.
        $this->vulnerable = ['twig/twig' => ['3.31.1', '3.32.1'], 'doctrine/doctrine-bundle' => ['3.4.2']];
        $this->site(['symfony/yaml' => '8.1.*'], ['policy' => ['advisories' => ['ignore-id' => ['PKSA-own']]]], ['doctrine/doctrine-bundle' => '3.3.0']);
        $plan = $this->plan();

        self::assertSame('0.7.0', $plan->quireTo());
        self::assertSame('3.3.0', $plan->to->versions['doctrine/doctrine-bundle']);
        self::assertSame(['twig/twig'], array_keys($plan->advisoriesAfter));
        self::assertStringContainsString('PKSA-own', $plan->composerJson, 'What the site allows itself stays,');
        self::assertStringNotContainsString(self::advisory('twig/twig', '3.31.1'), $plan->composerJson, 'and nothing is added to it.');
    }

    public function testAFlawedVersionIsntTakenWhenAnotherWillDo(): void
    {
        $this->vulnerable = ['twig/twig' => ['3.32.1']];
        $this->site(['symfony/yaml' => '8.1.*']);

        self::assertSame('3.31.1', $this->plan()->to->versions['twig/twig']);
    }

    /**
     * @param array<string, string> $lines  What its composer.json requires beside quire/core
     * @param array<string, mixed>  $config
     * @param array<string, string> $locked Versions its lock has instead of the usual ones
     */
    private function site(array $lines, array $config = [], array $locked = []): void
    {
        $core = static fn (string $symfony): array => ['symfony/yaml' => $symfony, 'twig/twig' => '^3.31'];
        $this->repository([
            'quire/core' => ['0.6.1' => $core('^8.1'), '0.7.0' => $core('^8.2')],
            'quire/site' => ['0.7.0' => ['quire/core' => '^0.7', 'symfony/yaml' => '^8.2', 'doctrine/doctrine-bundle' => '^3.3']],
            'symfony/yaml' => ['8.1.15' => [], '8.2.2' => []],
            'twig/twig' => ['3.31.1' => [], '3.32.1' => []],
            'doctrine/doctrine-bundle' => ['3.3.0' => [], '3.4.2' => []],
            'acme/old' => ['1.0.0' => ['symfony/yaml' => '~8.1.0']],
        ]);
        $versions = ['quire/core' => '0.6.1', 'symfony/yaml' => '8.1.15', 'twig/twig' => '3.31.1', 'doctrine/doctrine-bundle' => '3.4.2', 'acme/old' => '1.0.0', ...$locked];
        new Filesystem()->dumpFile($this->paths->site($this->name).'/composer.json', json_encode([
            'require' => ['quire/core' => '^0.6', ...$lines],
            'repositories' => [['type' => 'composer', 'url' => 'file://'.$this->root.'/packages'], ['packagist.org' => false]],
            'config' => (object) $config,
            'extra' => ['symfony' => ['require' => '8.1.*']],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        new Filesystem()->dumpFile($this->paths->site($this->name).'/composer.lock', LockTest::lock(isset($lines['acme/old']) ? $versions : array_diff_key($versions, ['acme/old' => true]))->content);
    }

    /**
     * A Composer repository in files, as Packagist serves its own: each package's versions, and those
     * with advisories.
     *
     * @param array<string, array<string, array<string, string>>> $packages Package => version => what it requires
     */
    private function repository(array $packages): void
    {
        $directory = $this->root.'/packages';
        new Filesystem()->dumpFile($directory.'/packages.json', json_encode([
            'packages' => [],
            'metadata-url' => 'file://'.$directory.'/p2/%package%.json',
            'available-packages' => array_keys($packages),
            'security-advisories' => ['metadata' => true, 'query-all' => true],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));

        foreach ($packages as $name => $versions) {
            $releases = [];

            foreach ($versions as $version => $require) {
                $releases[] = [...LockTest::package($name, $version, 'quire/site' === $name ? 'metapackage' : 'library'), 'require' => (object) $require];
            }

            new Filesystem()->dumpFile($directory.'/p2/'.$name.'.json', json_encode([
                'packages' => [$name => $releases],
                'security-advisories' => array_map(static fn (string $version): array => ['advisoryId' => self::advisory($name, $version), 'affectedVersions' => $version], $this->vulnerable[$name] ?? []),
            ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
            new Filesystem()->dumpFile($directory.'/p2/'.$name.'~dev.json', json_encode(['packages' => [$name => []]], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        }
    }

    private static function advisory(string $package, string $version): string
    {
        return 'PKSA-'.hash('crc32b', $package.$version);
    }

    private function plan(): UpdatePlan
    {
        $scripted = new ScriptedRunner([
            'composer create-project' => static function (array $command): ProcessResult {
                new Filesystem()->dumpFile($command[3].'/Dockerfile', 'FROM '.$command[4]);

                return ScriptedRunner::ok($command);
            },
            'composer audit' => function (array $command, ?string $directory): ProcessResult {
                $advisories = [];

                foreach (Lock::read($directory.'/composer.lock')->versions as $package => $version) {
                    if (\in_array($version, $this->vulnerable[$package] ?? [], true)) {
                        $advisories[$package] = [['advisoryId' => self::advisory($package, $version), 'title' => 'Flaw', 'cve' => null, 'link' => null, 'severity' => 'high']];
                    }
                }

                return new ProcessResult($command, [] === $advisories ? 0 : 1, json_encode(['advisories' => $advisories], \JSON_THROW_ON_ERROR), '');
            },
        ]);
        $runner = new readonly class($scripted) implements ProcessRunner {
            public function __construct(private ScriptedRunner $scripted)
            {
            }

            #[\Override]
            public function run(array $command, array $env = [], ?string $directory = null, float $timeout = 600, ?\Closure $output = null, ?string $input = null, ?string $inputFile = null): ProcessResult
            {
                return 'update' === ($command[1] ?? null)
                    ? new SymfonyProcessRunner()->run($command, $env, $directory, $timeout, $output, $input, $inputFile)
                    : $this->scripted->run($command, $env, $directory, $timeout, $output, $input, $inputFile);
            }
        };

        return new UpdatePlanner(new Composer($runner), new SkeletonInstaller($runner), $this->paths)->plan($this->name, '0.7.0');
    }

    /**
     * @return array<string, string>
     */
    private function required(UpdatePlan $plan): array
    {
        /** @var array{require: array<string, string>} $json */
        $json = json_decode($plan->composerJson, true, 512, \JSON_THROW_ON_ERROR);

        return $json['require'];
    }
}
