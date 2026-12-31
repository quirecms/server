<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Operation;

use Quire\Server\Backup\IncompleteBackup;
use Quire\Server\Backup\SiteDatabaseDumps;
use Quire\Server\Database\SiteDatabases;
use Quire\Server\Docker\Builders;
use Quire\Server\Docker\Compose;
use Quire\Server\Docker\ComposeFiles;
use Quire\Server\Docker\ComposePolicy;
use Quire\Server\Docker\PolicyViolation;
use Quire\Server\Docker\RuntimeImages;
use Quire\Server\Docker\SkeletonInstaller;
use Quire\Server\FrontDoor\DomainDirectory;
use Quire\Server\Git\DeployKeys;
use Quire\Server\Git\Git;
use Quire\Server\Git\Repository;
use Quire\Server\Operation\OperationLog;
use Quire\Server\Operation\SiteManager;
use Quire\Server\Operation\SiteRequest;
use Quire\Server\Process\ProcessResult;
use Quire\Server\Process\ProcessRunner;
use Quire\Server\Registry\RuntimeBuilds;
use Quire\Server\Registry\RuntimeFloors;
use Quire\Server\Registry\SiteGit;
use Quire\Server\Registry\SiteLock;
use Quire\Server\Registry\SiteNetworks;
use Quire\Server\Registry\SiteRegistry;
use Quire\Server\Site\Domain;
use Quire\Server\Site\ServerPaths;
use Quire\Server\Site\Site;
use Quire\Server\Site\SiteFiles;
use Quire\Server\Site\SiteName;
use Quire\Server\Tests\GateFixture;
use Quire\Server\Tests\Registry\RegistryTestCase;
use Quire\Server\Update\ContractNotKept;
use Quire\Server\Update\ReleaseCheck;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

/**
 * Adding and removing sites, with Docker and Composer scripted (what they'd print), and the real
 * registry, PostgreSQL, files and front door folder: above all, what's undone when a step fails.
 */
final class SiteManagerTest extends RegistryTestCase
{
    /** @var array<string, string> The BuildKit builders' containers there are, and the BuildKit each was created with (Builders) */
    private array $builders = [];

    /** @var list<string> The builders stopped, in order */
    private array $stopped = [];

    /** @var list<string> The builders registered in the site's Docker configuration */
    private array $registered = [];

    private string $root;
    private SiteName $name;
    private ServerPaths $paths;
    private SiteRegistry $registry;
    private OperationLog $operations;
    private SiteDatabases $databases;
    private DomainDirectory $frontDoor;

    /** @var list<list<string>> */
    private array $commands = [];

    /** @var array<string, \Closure(list<string>): ProcessResult> What a command prints, by its first words */
    private array $script = [];

    /** Whether the site's configuration has its own PostgreSQL (an adopted site's) */
    private bool $ownDatabase = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/quire-server-'.bin2hex(random_bytes(6));
        $this->paths = new ServerPaths($this->root);
        $this->name = new SiteName('t'.bin2hex(random_bytes(3)).'-jane');
        $this->registry = new SiteRegistry($this->connection, $this->schema);
        $this->operations = new OperationLog($this->connection, $this->schema);
        $this->databases = new SiteDatabases($this->connection);
        $this->frontDoor = new DomainDirectory($this->paths->domains());

        $this->script = [
            'composer create-project' => static function (array $command): ProcessResult {
                mkdir(self::argument($command, 3), 0o755, true);
                file_put_contents(self::argument($command, 3).'/compose.yaml', "services: {}\n");

                return self::ok($command, "Installing quire/skeleton (v0.1.1)\n");
            },
            'docker compose config' => fn (array $command): ProcessResult => self::ok($command, json_encode($this->config(), \JSON_THROW_ON_ERROR)),
            'docker compose build' => static fn (array $command): ProcessResult => self::ok($command, "Built\n"),
            'docker compose up' => static fn (array $command): ProcessResult => self::ok($command, "Started\n"),
            'docker compose exec' => static fn (array $command): ProcessResult => match ($command[12] ?? '') {
                // A site with no extension and its files on its own disks
                'quire:about' => self::ok($command, '{"contract": 1, "extensions": [], "storage": [{"name": "media", "adapter": "local", "public": true, "location": "local: /app/storage/public/media", "in_use": true}]}'),
                'quire:install' => self::ok($command, "Quire is installed.\n [WARNING] The admin's password is: Sup3rSecretAdminPw\n"),
                'quire:backup' => self::ok($command, "Backed up.\n"),
                default => self::ok($command, ''),
            },
            'docker compose cp' => static function (array $command): ProcessResult {
                file_put_contents(self::argument($command, 11), 'backup');

                return self::ok($command, '');
            },
            'docker compose down' => static fn (array $command): ProcessResult => self::ok($command, "Removed\n"),
            'docker compose stop' => static fn (array $command): ProcessResult => self::ok($command, "Stopped\n"),
            // Each site's own BuildKit (Builders), created on the gate's trusted socket
            'docker container inspect' => fn (array $command): ProcessResult => isset($this->builders[self::argument($command, 5)]) ? self::ok($command, $this->builders[self::argument($command, 5)].' true') : new ProcessResult(self::strings($command), 1, '', 'Error: No such container'),
            'docker container run' => function (array $command): ProcessResult {
                $this->builders[self::argument($command, 5)] = Builders::BUILDKIT;

                return self::ok($command, "abc123\n");
            },
            'docker container rm' => function (array $command): ProcessResult {
                unset($this->builders[self::argument($command, 4)]);

                return self::ok($command, '');
            },
            'docker network inspect' => static fn (array $command): ProcessResult => self::ok($command, ''),
            // The site's containers, to see whether they were made before the gate hardened them: none here
            'docker container ls' => static fn (array $command): ProcessResult => self::ok($command, ''),
            // Registered in the site's Docker configuration (its socket)
            'docker buildx inspect' => fn (array $command): ProcessResult => '--bootstrap' === self::argument($command, 3) || \in_array(self::argument($command, 3), $this->registered, true) ? self::ok($command, '') : new ProcessResult(self::strings($command), 1, '', 'ERROR: no builder found'),
            'docker buildx create' => function (array $command): ProcessResult {
                $this->registered[] = self::argument($command, 4);

                return self::ok($command, '');
            },
            'docker volume rm' => static fn (array $command): ProcessResult => self::ok($command, ''),
            // After each build: its cache trimmed, its builder stopped (Builders::release)
            'docker buildx prune' => static fn (array $command): ProcessResult => self::ok($command, ''),
            'docker container stop' => function (array $command): ProcessResult {
                $this->stopped[] = self::argument($command, 5);

                return self::ok($command, '');
            },
            // The server's PostgreSQL, where a site's database is dumped and restored (SiteDatabaseDumps)
            'docker ps --quiet' => static fn (array $command): ProcessResult => self::ok($command, "abcdef123456\n"),
            'docker exec -e' => static fn (array $command): ProcessResult => self::ok($command, ''),
            'docker cp --quiet' => static function (array $command): ProcessResult {
                file_put_contents(self::argument($command, 4), 'the site\'s own tables');

                return self::ok($command, '');
            },
            'docker exec abcdef123456' => static fn (array $command): ProcessResult => self::ok($command, ''),
            'docker exec --interactive' => static fn (array $command): ProcessResult => self::ok($command, ''),
            ...GateFixture::networkScript(),
        ];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->databases->drop($this->name);
        new Filesystem()->remove($this->root);
        parent::tearDown();
    }

    public function testAddingASite(): void
    {
        $said = [];
        $added = $this->manager()->add($this->request(), 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        });

        self::assertSame(Site::RUNNING, $added->site->status);
        self::assertSame('Sup3rSecretAdminPw', $added->adminPassword, 'Shown once to whoever asked.');
        self::assertSame(['Recording the site', 'Getting Quire ^0.1', 'Creating its database', 'Writing its settings', 'Checking and building it (a few minutes)', 'Starting it', 'Installing it', 'Opening it to visitors'], $said);
        self::assertSame([$this->name->value, $this->name->value], array_values($this->frontDoor->all()), 'Both domains open.');
        self::assertTrue($this->databases->exists($this->name));

        // Composer never runs the skeleton's code; the policy is checked before building and starting.
        self::assertSame(['composer', 'create-project', 'quire/skeleton', $this->paths->site($this->name), '^0.1', '--no-install', '--no-scripts', '--no-plugins', '--no-interaction', '--no-progress', '--no-ansi'], $this->commands[0]);
        self::assertSame(['config', 'build', 'config', 'up', 'exec', 'exec', 'cp'], array_map(static fn (array $command): string => $command[8], $this->commands()));
        self::assertFileExists($this->paths->site($this->name).'/composer.lock', 'The versions its image was built with, recorded in its folder.');

        $env = (string) file_get_contents($this->paths->site($this->name).'/prod.env');
        self::assertSame('0600', substr(\sprintf('%o', fileperms($this->paths->site($this->name).'/prod.env')), -4));
        self::assertMatchesRegularExpression("/^QUIRE_DATABASE_PASSWORD='[0-9a-f]{48}'\$/m", $env);
        self::assertMatchesRegularExpression("/^APP_SECRET='[0-9a-f]{64}'\$/m", $env);
        $override = (string) file_get_contents($this->paths->site($this->name).'/compose.server.yaml');
        self::assertStringContainsString('${QUIRE_DATABASE_PASSWORD}', $override, 'It names the variable…');
        // On its own link: the front door finds it there by its domains, PostgreSQL is there,
        // and the front door's address is the only proxy it trusts
        /** @var array{services: array{php: array{networks: mixed, environment: array<string, mixed>}, worker: array{networks: mixed, stop_grace_period?: string}}, networks: array<string, mixed>} $written */
        $written = Yaml::parse($override, Yaml::PARSE_CUSTOM_TAGS);
        $link = 'quire-link-'.$this->name->value;
        self::assertSame([
            // "edge.<domain>" for the front door, its only name there
            'php' => ['default' => null, $link => ['aliases' => ['edge.jane.example.quire.internal', 'edge.www.jane.example.quire.internal']]],
            'worker' => ['default' => null, $link => null],
            'link' => ['external' => true],
            'own' => ['ipam' => ['config' => [['subnet' => '10.72.0.32/27']]]],
            'proxies' => '10.72.0.2',
            // 4 PHP threads, not FrankenPHP's 2 a CPU
            'threads' => 'num 4',
            // Time for the worker to finish its job when it's stopped
            'grace' => '30s',
        ], [
            'php' => $written['services']['php']['networks'] ?? null,
            'worker' => $written['services']['worker']['networks'] ?? null,
            'link' => $written['networks'][$link] ?? null,
            'own' => $written['networks']['default'] ?? null,
            'proxies' => $written['services']['php']['environment']['SYMFONY_TRUSTED_PROXIES'] ?? null,
            'threads' => $written['services']['php']['environment']['FRANKENPHP_WORKER_CONFIG'] ?? null,
            'grace' => $written['services']['worker']['stop_grace_period'] ?? null,
        ]);
        self::assertDoesNotMatchRegularExpression('/\bquire-(edge|data)\b/', $override, 'None of the networks all sites shared.');
        self::assertStringNotContainsString('private_ranges', $override);
        self::assertStringNotContainsString($this->envValue($env, 'QUIRE_DATABASE_PASSWORD'), $override, '…never the secret: the override holds none.');
        self::assertStringNotContainsString($this->envValue($env, 'APP_SECRET'), $override);

        $operation = $this->operations->latest()[0];
        self::assertSame(['site.add', 'succeeded', 'darko'], [$operation['action'], $operation['status'], $operation['requested_by']]);
        $log = implode("\n", $this->operations->lines($operation['id']));
        self::assertStringNotContainsString('Sup3rSecretAdminPw', $log, 'The admin\'s password never reaches the log.');
        self::assertStringContainsString('[secret]', $log);
        self::assertStringNotContainsString($this->envValue($env, 'QUIRE_DATABASE_PASSWORD'), $log);
        self::assertStringNotContainsString($this->envValue($env, 'APP_SECRET'), $log);
    }

    public function testASiteWhoseQuireKeepsANewerServerContractIsntAdded(): void
    {
        // Code the feed doesn't list (e.g. a branch): its own quire:about says so once it runs.
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => match ($command[12] ?? '') {
            'quire:about' => self::ok($command, (string) json_encode(['contract' => ReleaseCheck::CONTRACT + 1])),
            default => self::ok($command, ''),
        };

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It was added.');
        } catch (ContractNotKept $e) {
            self::assertStringContainsString(\sprintf('keeps server contract %d; this server knows up to %d: update the server first', ReleaseCheck::CONTRACT + 1, ReleaseCheck::CONTRACT), $e->getMessage());
        }

        self::assertNotContains('quire:install', array_map(static fn (array $command): string => $command[12] ?? '', $this->commands), 'Nothing is done with it.');
        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status, 'Undone: its name is free again.');
        self::assertFalse($this->databases->exists($this->name));
        self::assertSame([], $this->frontDoor->all(), 'Never opened.');
        self::assertSame('failed', $this->operations->latest()[0]['status']);
    }

    public function testASiteWhoseReportIsntOneIsntAdded(): void
    {
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => match ($command[12] ?? '') {
            'quire:about' => self::ok($command, '{"contract": "2"}'),
            default => self::ok($command, ''),
        };

        $this->expectException(ContractNotKept::class);
        $this->expectExceptionMessageIsOrContains('which it keeps can\'t be told');
        $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
    }

    public function testANewSiteIsntBuiltOnAMachineWithoutRoomForIt(): void
    {
        $meminfo = $this->root.'/meminfo';
        new Filesystem()->dumpFile($meminfo, "MemTotal:       32859000 kB\nMemAvailable:     921600 kB\n");

        try {
            $this->manager(memory: new \Quire\Server\Host\Memory(1536, $meminfo))->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('Refused.');
        } catch (\DomainException $e) {
            self::assertStringStartsWith('This server has 900 MB of memory free: building a new site takes about 1.5 GB', $e->getMessage());
        }

        self::assertNull($this->registry->get($this->name), 'Refused before anything was made: no site,');
        self::assertDirectoryDoesNotExist($this->paths->site($this->name), 'no folder,');
        self::assertFalse($this->databases->exists($this->name), 'no database.');

        // With room, it's added as ever
        new Filesystem()->dumpFile($meminfo, "MemTotal:       32859000 kB\nMemAvailable:    8000000 kB\n");
        self::assertSame(Site::RUNNING, $this->manager(memory: new \Quire\Server\Host\Memory(1536, $meminfo))->add($this->request(), 'cli', 'darko', static fn (): null => null)->site->status);
    }

    public function testAFailedInstallUndoesEverything(): void
    {
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => 'quire:install' === ($command[12] ?? '')
            ? new ProcessResult(self::strings($command), 1, '', "The database refused the connection.\n")
            : self::ok($command, '{"contract": 1}');

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('A site that didn\'t install was added.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('The database refused the connection', $e->getMessage());
        }

        $this->assertNothingLeft();
        self::assertSame('failed', $this->operations->latest()[0]['status']);
    }

    public function testAFailedBuildUndoesEverything(): void
    {
        $this->script['docker compose build'] = static fn (array $command): ProcessResult => new ProcessResult(self::strings($command), 1, '', "no space left on device\n");
        // Undone last first: its containers stopped while its folder (their Compose files) and database are there
        $at = [];
        $this->script['docker compose down'] = function (array $command) use (&$at): ProcessResult {
            $at = [is_file($this->paths->site($this->name).'/compose.yaml'), $this->databases->exists($this->name)];

            return self::ok($command, '');
        };

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('no space left on device', $e->getMessage());
        }

        $this->assertNothingLeft();
        self::assertContains('down', array_map(static fn (array $command): string => $command[8] ?? '', $this->commands), 'Its containers and volumes removed.');
        self::assertSame([true, true], $at, 'Last first: stopped before its folder and database went.');
        self::assertSame('failed', $this->operations->latest()[0]['status']);

        // Its name and domains are free to try again.
        unset($this->script['docker compose build']);
        $this->script['docker compose build'] = static fn (array $command): ProcessResult => self::ok($command, '');
        self::assertSame(Site::RUNNING, $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null)->site->status);
    }

    public function testABuildADownloadFailedOnTheWayIsTriedOnceMore(): void
    {
        $failed = (string) file_get_contents(__DIR__.'/../Process/fixtures/fail-build-download-504.txt');
        $builds = 0;
        $this->script['docker compose build'] = static function (array $command) use (&$builds, $failed): ProcessResult {
            ++$builds;

            return 1 === $builds ? new ProcessResult(self::strings($command), 1, '', $failed) : self::ok($command, '');
        };

        self::assertSame(Site::RUNNING, $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null)->site->status);
        self::assertSame(2, $builds, 'GitHub\'s 504 passes by itself: once more.');
        $id = $this->operations->latest()[0]['id'];
        self::assertStringContainsString('A download failed on the way (api.github.com answered HTTP 504', implode("\n", $this->operations->lines($id)));
    }

    public function testABuildWhoseDownloadItsHostRefusedIsTriedOnceMore(): void
    {
        $failed = (string) file_get_contents(__DIR__.'/../Process/fixtures/fail-build-download-refused.txt');
        $builds = 0;
        $this->script['docker compose build'] = static function (array $command) use (&$builds, $failed): ProcessResult {
            ++$builds;

            return 1 === $builds ? new ProcessResult(self::strings($command), 1, '', $failed) : self::ok($command, '');
        };

        self::assertSame(Site::RUNNING, $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null)->site->status);
        self::assertSame(2, $builds);
        $lines = implode("\n", $this->operations->lines($this->operations->latest()[0]['id']));
        self::assertStringContainsString('A download failed on the way (dragonmantank/cron-expression couldn\'t be downloaded: Could not authenticate against github.com', $lines);
    }

    public function testABuildWhoseHostCouldntBeReachedIsTriedOnceMoreInAll(): void
    {
        $unreachable = 'Failed to connect to cdn.jsdelivr.net port 443 after 1 ms: Could not connect to server for "https://cdn.jsdelivr.net/npm/crelt@1.0.7/+esm".';
        $failures = [$unreachable, (string) file_get_contents(__DIR__.'/../Process/fixtures/fail-build-download-504.txt')];
        $builds = 0;
        $this->script['docker compose build'] = static function (array $command) use (&$builds, $failures): ProcessResult {
            return new ProcessResult(self::strings($command), 1, '', $failures[$builds++] ?? 'a third build');
        };

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('api.github.com answered HTTP 504', $e->getMessage(), 'What the second one failed with.');
        }

        self::assertSame(2, $builds, 'One more in all, not one for each kind of failure.');
        $lines = implode("\n", $this->operations->lines($this->operations->latest()[0]['id']));
        self::assertStringContainsString('A download failed on the way (cdn.jsdelivr.net couldn\'t be reached from this server). Trying again', $lines);
        $this->assertNothingLeft();
    }

    public function testABuildWhoseDownloadFailsTwiceSaysWhyAndWhatToDo(): void
    {
        $failed = (string) file_get_contents(__DIR__.'/../Process/fixtures/fail-build-download-504.txt');
        $builds = 0;
        $this->script['docker compose build'] = static function (array $command) use (&$builds, $failed): ProcessResult {
            ++$builds;

            return new ProcessResult(self::strings($command), 1, '', $failed);
        };

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('api.github.com answered HTTP 504 while symfony/process was downloaded', $e->getMessage());
            self::assertStringContainsString('Try again in a few minutes', $e->getMessage());
            self::assertStringNotContainsString('site\'s code', $e->getMessage(), 'Not the owner\'s to fix.');
        }

        self::assertSame(2, $builds, 'Only once more.');
        $this->assertNothingLeft();
    }

    public function testABuildThatFailsForGoodIsntTriedAgain(): void
    {
        $builds = 0;
        $this->script['docker compose build'] = static function (array $command) use (&$builds): ProcessResult {
            ++$builds;

            return new ProcessResult(self::strings($command), 1, '', "no space left on device\n");
        };

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (\RuntimeException) {
        }

        self::assertSame(1, $builds);
    }

    public function testCodeQuireDidntReleaseIsNeverBuilt(): void
    {
        // Packagist serves quire/core 0.1.3 from another commit than the one Quire released (a moved tag)
        $this->script['composer create-project'] = static function (array $command): ProcessResult {
            mkdir(self::argument($command, 3), 0o755, true);
            file_put_contents(self::argument($command, 3).'/compose.yaml', "services: {}\n");
            $commit = str_repeat('e', 40);
            file_put_contents(self::argument($command, 3).'/composer.lock', (string) json_encode(['packages' => [['name' => 'quire/core', 'version' => 'v0.1.3', 'dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/quirecms/core/zipball/'.$commit, 'reference' => $commit]]]]));

            return self::ok($command, "Installing quire/skeleton (v0.1.3)\n");
        };
        $this->script['curl -fsSL'] = static function (array $command): ProcessResult {
            if (\in_array('%{url_effective}', $command, true)) {
                return self::ok($command, 'https://github.com/quirecms/framework/releases/tag/v0.1.3');
            }

            $at = array_search('-o', $command, true);
            $last = self::argument($command, \count($command) - 1);
            $release = ['version' => '0.1.3', 'date' => '2026-11-04', 'security' => [], 'notes' => 'N.', 'upgrade' => null, 'requires' => ['php' => '>=8.5.11', 'postgresql' => 18, 'server_contract' => 1], 'packages' => ['quire/core' => str_repeat('d', 40)]];
            file_put_contents(self::argument($command, \is_int($at) ? $at + 1 : 0), str_ends_with($last, '.json') && !str_ends_with($last, 'sigstore.json') ? (string) json_encode(['schema' => 1, 'releases' => [$release]]) : '{}');

            return self::ok($command, '');
        };
        $this->script['cosign verify-blob'] = static fn (array $command): ProcessResult => self::ok($command, '');

        try {
            $this->manager(checksCode: true)->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It was built.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('quire/core 0.1.3 isn\'t the code Quire released', $e->getMessage());
        }

        self::assertNotContains('build', array_map(static fn (array $command): string => $command[8] ?? '', $this->commands), 'Nothing was built.');
        $this->assertNothingLeft();
    }

    public function testARestoredSiteKeepsItsBackupsMailerOnlyWhenAsked(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $said = [];
        $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, ['snapshot' => '1a2b3c4d'], 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        }, mailer: SiteManager::MAILER_BACKUP);

        self::assertStringContainsString("MAILER_DSN='smtp://mail.example.com:587'", (string) file_get_contents($this->paths->site($this->name).'/prod.env'), 'A real move: its own.');
        self::assertContains('It sends email with its backup\'s mailer, as asked: smtp://mail.example.com:587', $said);
    }

    public function testARestoredSiteGetsThisServersMailerOnlyWhenAsked(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, ['snapshot' => '1a2b3c4d'], 'cli', 'darko', static fn (): null => null, mailer: SiteManager::MAILER_SERVER);

        self::assertStringContainsString("MAILER_DSN='smtp://mailer:25'", (string) file_get_contents($this->paths->site($this->name).'/prod.env'));
    }

    /**
     * Its code's own .env names a mailer (a Git mode site's, or one committed to its folder): with
     * MAILER_DSN left out of prod.env, Symfony would take that one. "None" is written as none.
     */
    public function testNoneIsWrittenSoTheSitesOwnEnvFilesDontDecide(): void
    {
        [$code, $backup] = $this->backedUpSite();
        new Filesystem()->dumpFile($code.'/.env.prod', "MAILER_DSN=smtp://original:token@smtp.original.example:587\n");
        $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, ['snapshot' => '1a2b3c4d'], 'cli', 'darko', static fn (): null => null);

        self::assertStringContainsString("MAILER_DSN='null://null'", (string) file_get_contents($this->paths->site($this->name).'/prod.env'), 'prod.env is the containers\' environment, which wins over .env.prod.');
        self::assertSame('', $this->manager()->mailer($this->name), '"site:mail" says: nothing.');
    }

    public function testASiteRestoredOnAServerWithoutAMailerSendsNoEmail(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $said = [];
        $this->manager(mailer: '')->restoreAsNew($this->name, $this->request()->domains, $code, $backup, ['snapshot' => '1a2b3c4d'], 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        }, mailer: SiteManager::MAILER_SERVER);

        self::assertStringContainsString("MAILER_DSN='null://null'", (string) file_get_contents($this->paths->site($this->name).'/prod.env'), 'This server\'s, asked for: it has none.');
        self::assertSame('', $this->manager(mailer: '')->mailer($this->name), '"site:mail" says: nothing.');
        self::assertContains('It sends no email (this server has no mailer): "quire-server site:mail '.$this->name->value.'" gives it a mailer (--keep-mailer keeps its backup\'s, --server-mailer gives it this server\'s)', $said);
    }

    public function testRestoringABackupAsANewSite(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $said = [];
        $site = $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, ['snapshot' => '1a2b3c4d', 'from_site' => 'jane'], 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        });

        self::assertSame(Site::RUNNING, $site->status);
        self::assertSame(['Recording the site', 'Putting its code in place, as the backup has it', 'Creating its database', 'Writing its settings', 'It sends no email: "quire-server site:mail '.$this->name->value.'" gives it a mailer (--keep-mailer keeps its backup\'s, --server-mailer gives it this server\'s)', 'Checking and building it (a few minutes)', 'Starting it', 'Restoring its database and files from the backup', 'Opening it to visitors'], $said);
        $directory = $this->paths->site($this->name);
        self::assertSame('<?php // the site\'s own code', file_get_contents($directory.'/src/Kernel.php'), 'Its code, as backed up.');
        self::assertFileDoesNotExist($directory.'/prod.env.before-server');

        // Its settings are its own: none of the backed-up site's secrets.
        $env = (string) file_get_contents($directory.'/prod.env');
        self::assertStringNotContainsString('the-old-secret', $env);
        self::assertStringNotContainsString('the-old-password', $env);
        self::assertStringContainsString("COMPOSE_FILE='compose.yaml:compose.prod.yaml:compose.server.yaml'", $env, 'The server\'s.');
        self::assertStringNotContainsString('elsewhere', $env);
        // Its owner's own settings, as they were
        self::assertStringContainsString("QUIRE_STORAGE_BUCKET='jane-files'", $env);
        // No email at all, written as such: a copy mustn't email the original's users, from any sender
        self::assertStringContainsString("MAILER_DSN='null://null'", $env);
        self::assertStringNotContainsString('mail.example.com', $env);
        self::assertStringNotContainsString('smtp://mailer:25', $env, 'Not this server\'s either, though it has one.');
        self::assertMatchesRegularExpression("/^APP_SECRET='[0-9a-f]{64}'\$/m", $env);
        self::assertStringNotContainsString('old-site', (string) file_get_contents($directory.'/compose.server.yaml'));
        self::assertTrue($this->databases->exists($this->name));

        // Its data restored, streamed in; never installed afresh.
        $consoles = $this->consoles();
        self::assertContains('quire:restore', $consoles);
        self::assertNotContains('quire:install', $consoles);
        self::assertSame([$this->name->value, $this->name->value], array_values($this->frontDoor->all()));
        self::assertSame(['site.restore_as_new', 'succeeded'], [$this->operations->latest()[0]['action'], $this->operations->latest()[0]['status']]);
        // Checked, built and started with the server's override, like any site
        self::assertSame(['config', 'build', 'config', 'up'], \array_slice(array_values(array_filter(array_map(static fn (array $command): string => $command[8] ?? '', $this->commands()), static fn (string $sub): bool => \in_array($sub, ['config', 'build', 'up'], true))), 0, 4));
        self::assertStringContainsString('quire-link-'.$this->name->value, (string) file_get_contents($directory.'/compose.server.yaml'), 'On its own link.');
    }

    public function testARestoreAsANewSiteRestoresWithNothingOfItRunning(): void
    {
        [$code, $backup] = $this->backedUpSite();

        $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null);

        $compose = array_values(array_filter($this->commands(), static fn (array $command): bool => \in_array($command[8], ['up', 'stop', 'run', 'exec'], true)));
        $steps = array_map(static fn (array $command): string => $command[8].' '.implode(' ', match ($command[8]) {
            'up' => array_values(array_filter(\array_slice($command, (int) array_search('--no-build', $command, true) + 1), static fn (string $part): bool => !str_starts_with($part, '--'))),
            'stop' => \array_slice($command, 9),
            default => [self::asExec($command)[12] ?? ''],
        }), $compose);
        $restore = (int) array_search('run quire:restore', $steps, true);
        // Its web container for its checks, then stopped: the backup is restored with nothing of it running
        self::assertSame(['up php', 'stop worker php', 'run quire:restore', 'up '], \array_slice(array_values(array_filter($steps, static fn (string $step): bool => !str_starts_with($step, 'exec'))), 0, 4));
        self::assertSame('stop worker php', $steps[$restore - 1], 'Nothing of it ran on its database while it was replaced.');
        $run = $compose[$restore];
        self::assertSame('QUIRE_SKIP_MIGRATIONS=1', $run[(int) array_search('-e', $run, true) + 1], 'Migrations run when it starts, on the restored database.');
        self::assertSame('php', self::asExec($run)[10]);
    }

    public function testARestoredCopysGoogleAnalyticsIsOff(): void
    {
        // Its visits would count as the original's (the backup's database has its measurement ID).
        [$code, $backup] = $this->backedUpSite();
        $this->about(['extensions' => [['id' => 'quire-analytics', 'package' => 'quire/analytics', 'status' => 'enabled']]]);
        $said = [];
        $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        });

        $cleared = array_values(array_filter($this->commands, static fn (array $command): bool => 'quire:settings:clear' === ($command[12] ?? null)));
        self::assertCount(1, $cleared);
        self::assertSame('quire-analytics.ga4_id', $cleared[0][13] ?? null);
        self::assertGreaterThan(array_search('quire:restore', $this->consoles(), true), array_search('quire:settings:clear', $this->consoles(), true), 'After its database is the backup\'s.');
        self::assertNotContains('quire:settings:set', $this->consoles());
        self::assertContains('Its Google Analytics is off, so its visits don\'t count as the original\'s: set its measurement ID in its admin (Analytics), or restore with --keep-analytics to keep it', $said);
    }

    public function testARestoredCopyKeepsItsGoogleAnalyticsOnlyWhenAsked(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $this->about(['extensions' => [['id' => 'quire-analytics', 'package' => 'quire/analytics', 'status' => 'enabled']]]);
        $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null, keepAnalytics: true);

        self::assertNotContains('quire:settings:clear', $this->consoles());
    }

    public function testACopyWithoutAnalyticsHasNothingToTurnOff(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null);

        self::assertNotContains('quire:settings:clear', $this->consoles());
    }

    public function testACopyWhoseAnalyticsIsntEnabledLosesItsIdToo(): void
    {
        // Quire 0.3.2's quire:settings:clear removes it, declared or not: enabled later, it has none.
        [$code, $backup] = $this->backedUpSite();
        $this->about(['extensions' => [['id' => 'quire-analytics', 'package' => 'quire/analytics', 'status' => 'disabled']]]);
        $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null);

        self::assertContains('quire:settings:clear', $this->consoles());
    }

    public function testBefore032ACopyWhoseAnalyticsIsntEnabledIsToldItsIdStays(): void
    {
        // No quire:settings:clear, and its settings aren't declared while it's disabled.
        [$code, $backup] = $this->backedUpSite();
        $this->about(['extensions' => [['id' => 'quire-analytics', 'package' => 'quire/analytics', 'status' => 'disabled']]], settings: 'No setting "quire-analytics.ga4_id" is declared. Declare it with Extend\Settings::define() in extend.php.', clear: 'Command "quire:settings:clear" is not defined.');
        $said = [];
        $site = $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        });

        self::assertSame(Site::RUNNING, $site->status);
        self::assertContains('Its Google Analytics extension isn\'t enabled, so its measurement ID (the original\'s, if it had one) stays in its database: clear it in its admin before enabling the extension (Quire 0.3.2 and later remove it here)', $said);
    }

    public function testACopyWhoseAnalyticsCantBeTurnedOffIsntMade(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $this->about(['extensions' => [['id' => 'quire-analytics', 'package' => 'quire/analytics', 'status' => 'enabled']]], clear: 'The database is read-only.');

        try {
            $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It was made.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Turning its Google Analytics off', $e->getMessage());
        }

        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status);
        self::assertSame([], $this->frontDoor->all(), 'Never opened to visitors.');
    }

    public function testACopyOnTheOriginalsBucketIsntMade(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $this->about(['storage' => [
            ['name' => 'media', 'adapter' => 'local', 'public' => true, 'location' => 'local: /app/storage/public/media', 'in_use' => true],
            ['name' => 'photos', 'adapter' => 's3', 'public' => true, 'location' => 's3: jane-files/photos at https://s3.example.com', 'in_use' => true],
            ['name' => 'archive', 'adapter' => 'service', 'public' => false, 'location' => null, 'in_use' => false],
        ]]);

        try {
            $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It was made.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Its stored files are on storage outside the site, which the original uses too: the disk "photos" (s3: jane-files/photos at https://s3.example.com); the disk "archive" (service). A copy would change and delete the original\'s files there, and restoring it would write the backup\'s files there first.', $e->getMessage());
        }

        self::assertNotContains('quire:restore', $this->consoles(), 'Nothing of the backup was written anywhere.');
        $ups = array_values(array_filter($this->commands, static fn (array $command): bool => 'up' === ($command[8] ?? null)));
        self::assertCount(1, $ups, 'Its web container only: its workers never started (R1).');
        self::assertSame('php', array_last($ups[0]));
        $this->assertNothingLeft();
    }

    public function testACopySharesTheOriginalsStorageOnlyWhenAsked(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $this->about(['storage' => [['name' => 'photos', 'adapter' => 's3', 'public' => true, 'location' => 's3: jane-files', 'in_use' => true]]]);
        $said = [];
        $site = $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        }, sharedStorage: true);

        self::assertSame(Site::RUNNING, $site->status);
        self::assertContains('Its stored files stay on storage it shares with the original, as asked (--shared-storage): the disk "photos" (s3: jane-files)', $said);
    }

    public function testFromAQuireThatDoesntSayItsCodeDoes(): void
    {
        // Before 0.3.2, quire:about names no disks: the S3 adapter in its lock says it may have one.
        [$code, $backup] = $this->backedUpSite();
        file_put_contents($code.'/composer.lock', '{"packages": [{"name": "league/flysystem", "version": "3.30.0"}, {"name": "league/flysystem-aws-s3-v3", "version": "3.29.0"}]}');
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => match ($command[12] ?? '') {
            'quire:about' => self::ok($command, '{"contract": 1, "extensions": []}'),
            default => self::ok($command, ''),
        };

        try {
            $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It was made.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('its composer.lock has league/flysystem-aws-s3-v3, an adapter for storage outside the site', $e->getMessage());
        }

        self::assertSame([], array_values(array_filter($this->commands, static fn (array $command): bool => \in_array($command[8] ?? null, ['build', 'up'], true))), 'Before anything of it is built or runs (R1).');
        $this->assertNothingLeft();
    }

    public function testARestoreAsANewSiteThatFailsUndoesEverything(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => match ($command[12] ?? '') {
            'quire:restore' => new ProcessResult(self::strings($command), 1, '', "The backup is of another version of Quire.\n"),
            'quire:about' => self::ok($command, '{"contract": 1}'),
            default => self::ok($command, ''),
        };

        try {
            $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('another version of Quire', $e->getMessage());
        }

        self::assertFileDoesNotExist($this->paths->site($this->name).'/compose.yaml', 'Its folder moved away.');
        self::assertFalse($this->databases->exists($this->name));
        self::assertSame([], $this->frontDoor->all());
        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status);
        self::assertNull(new SiteNetworks($this->connection, $this->schema)->find($this->name), 'Its addresses are free again.');
        self::assertContains(['docker', 'network', 'rm', 'quire-link-'.$this->name->value], array_map(array_values(...), $this->commands), 'Its link is gone.');
        self::assertSame('failed', $this->operations->latest()[0]['status']);
    }

    public function testRestoringAGitModeSiteTakesItsCodeFromItsRepository(): void
    {
        [, $backup] = $this->backedUpSite();
        $commit = 'c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1';
        $this->script['git -c'] = static function (array $command): ProcessResult {
            // git clone: the branch's files, in the folder named last
            new Filesystem()->dumpFile(self::argument($command, \count($command) - 1).'/.git/info/exclude', '');

            return self::ok($command, '');
        };
        // The commit (and none of the server's files in it)
        $this->script['git -C'] = static fn (array $command): ProcessResult => self::ok($command, \in_array('ls-tree', self::strings($command), true) ? '' : $commit."\n");

        $site = $this->manager()->restoreAsNew($this->name, $this->request()->domains, new Repository('https://example.com/jane.git', 'main'), $backup, [], 'cli', 'darko', static fn (): null => null, poll: true);

        self::assertSame(Site::RUNNING, $site->status);
        $git = new SiteGit($this->connection, $this->schema)->of($this->name);
        self::assertSame(['https://example.com/jane.git', 'main', $commit, true], [$git['repository']->url ?? null, $git['repository']->branch ?? null, $git['deployed'] ?? null, $git['poll'] ?? null]);
        self::assertContains('quire:restore', $this->consoles());

        // Removed, its deploy key (which reads its repository) and its Git settings go with it.
        new Filesystem()->dumpFile($this->paths->keys($this->name).'/id_ed25519', 'its key');
        $this->manager()->remove($this->name, false, 'cli', 'darko', static fn (): null => null);
        self::assertDirectoryDoesNotExist($this->paths->keys($this->name));
        self::assertNull(new SiteGit($this->connection, $this->schema)->of($this->name));
        self::assertSame(['site.remove', 'succeeded'], [$this->operations->latest()[0]['action'], $this->operations->latest()[0]['status']]);

        $this->expectExceptionMessageIsOrContains('There\'s no site named');
        $this->manager()->remove($this->name, false, 'cli', 'darko', static fn (): null => null);
    }

    public function testOnlyASitesFolderIsRestoredAsOne(): void
    {
        [$code, $backup] = $this->backedUpSite();
        unlink($code.'/compose.prod.yaml');
        $this->expectExceptionMessageIsOrContains('isn\'t a Quire site\'s');
        $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null);
    }

    public function testAHostileConfigurationIsNeverBuilt(): void
    {
        $this->script['docker compose config'] = fn (array $command): ProcessResult => self::ok($command, json_encode(array_replace_recursive($this->config(), ['services' => ['php' => ['privileged' => true]]]), \JSON_THROW_ON_ERROR));

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It wasn\'t refused.');
        } catch (PolicyViolation $e) {
            self::assertStringContainsString('"privileged" runs privileged', $e->getMessage());
        }

        self::assertNotContains('build', array_map(static fn (array $command): string => $command[8] ?? '', $this->commands));
        self::assertNotContains('up', array_map(static fn (array $command): string => $command[8] ?? '', $this->commands));
        $this->assertNothingLeft();
    }

    public function testAnotherSitesDomainStaysItsOwn(): void
    {
        $this->registry->add(new SiteName('kim'), [new Domain('www.jane.example')], Site::SHARED_DATABASE, 'kim');
        $this->registry->setStatus(new SiteName('kim'), Site::RUNNING);
        $this->frontDoor->allow(new Domain('www.jane.example'), new SiteName('kim'));

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('A domain was taken twice.');
        } catch (\DomainException $e) {
            self::assertSame('The domain "www.jane.example" belongs to the site "kim".', $e->getMessage());
        }

        self::assertSame(['www.jane.example' => 'kim'], $this->frontDoor->all(), 'Kim\'s domain is still open, for kim.');
        self::assertSame([], $this->commands, 'Nothing was run.');
        self::assertFileDoesNotExist($this->paths->site($this->name));
    }

    public function testAFolderThatWasThereIsLeftAlone(): void
    {
        mkdir($this->paths->site($this->name), 0o755, true);
        file_put_contents($this->paths->site($this->name).'/precious.txt', 'not ours');

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t refuse.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('exists already', $e->getMessage());
        }

        self::assertSame('not ours', file_get_contents($this->paths->site($this->name).'/precious.txt'), 'Never moved or deleted.');
        self::assertNull($this->registry->get($this->name));
    }

    public function testANewSitesNameNeverNestsWithAnothers(): void
    {
        // "jane-shop" is there: jane's names would start with "jane-", and so would jane-shop's
        $this->registry->add(new SiteName($this->name->value.'-shop'), [new Domain('shop.example')], Site::SHARED_DATABASE, $this->name->value.'-shop');

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t refuse.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('"'.$this->name->value.'" and the site "'.$this->name->value.'-shop" would nest', $e->getMessage());
        }

        self::assertNull($this->registry->get($this->name), 'Refused before anything was made.');
        self::assertSame([], $this->commands, 'Nothing was run.');
        self::assertFileDoesNotExist($this->paths->site($this->name));
    }

    public function testASiteRestoredAsNewNeverNestsWithAnother(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $this->registry->add(new SiteName($this->name->value.'-shop'), [new Domain('shop.example')], Site::SHARED_DATABASE, $this->name->value.'-shop');

        try {
            $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, ['snapshot' => '1a2b3c4d'], 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t refuse.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('would nest', $e->getMessage());
        }

        self::assertNull($this->registry->get($this->name));
        self::assertFileDoesNotExist($this->paths->site($this->name));
    }

    public function testAnAdoptedSitesProjectNeverNestsWithAnothers(): void
    {
        $original = $this->siteInstalledByHand();
        $this->registry->add(new SiteName('kim'), [new Domain('kim.example')], Site::SHARED_DATABASE, $this->name->value.'-kim');

        try {
            $this->manager()->adopt($this->name, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t refuse.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('the site "'.$this->name->value.'-kim" would nest', $e->getMessage());
        }

        self::assertSame($original, file_get_contents($this->paths->site($this->name).'/prod.env'), 'Left as it ran.');
        self::assertFileDoesNotExist($this->paths->site($this->name).'/compose.server.yaml');
    }

    public function testARemovedSitesNameDoesntCount(): void
    {
        $shop = new SiteName($this->name->value.'-shop');
        $this->registry->add($shop, [new Domain('shop.example')], Site::SHARED_DATABASE, $shop->value);
        $this->registry->setStatus($shop, Site::REMOVED);

        $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);

        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
    }

    public function testEachSiteIsBuiltByARootlessBuilderOfItsOwnThatGoesWithIt(): void
    {
        $container = 'quire-buildkit-'.$this->name->value;
        // One of an older BuildKit, and another site's whose name starts with this one's
        $this->builders = [$container => 'moby/buildkit:v0.33.0-rootless@sha256:'.str_repeat('0', 64), $container.'-blog' => Builders::BUILDKIT];
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);

        self::assertContains(['docker', 'container', 'rm', '--force', $container], $this->dockerCommands(), 'The older one goes.');
        $run = array_first(array_filter($this->dockerCommands(), static fn (array $command): bool => 'run' === ($command[2] ?? null))) ?? [];
        self::assertSame([
            'docker', 'container', 'run', '--detach', '--name', $container, '--label', Builders::LABEL.'='.$this->name->value, '--label', 'com.quirecms.server.buildkit='.Builders::BUILDKIT,
            '--network', 'quire-sandbox',
            '--security-opt', 'seccomp=unconfined', '--security-opt', 'systempaths=unconfined', '--security-opt', 'no-new-privileges=false',
            '--pids-limit', '4096',
            '--volume', $container.'-state:/home/user/.local/share/buildkit',
            Builders::BUILDKIT,
        ], $run, 'Not privileged, no capabilities, no host paths or ports; no AppArmor option on a host without it.');
        self::assertMatchesRegularExpression('/^moby\/buildkit:v[0-9.]+-rootless@sha256:[0-9a-f]{64}\z/', Builders::BUILDKIT, 'Rootless, pinned by digest.');
        self::assertContains(['docker', 'buildx', 'create', '--name', 'site', '--driver', 'remote', 'docker-container://'.$container.'?context=quire'], $this->dockerCommands(), 'Reached through the site\'s own socket.');
        $build = array_first(array_filter($this->commands(), static fn (array $command): bool => 'build' === ($command[8] ?? null))) ?? [];
        $at = array_search('--builder', $build, true);
        self::assertIsInt($at);
        self::assertSame('site', $build[$at + 1] ?? null);
        self::assertEqualsCanonicalizing([$container => Builders::BUILDKIT, $container.'-blog' => Builders::BUILDKIT], $this->builders, 'The other site\'s stays.');
        // (On the site's own socket, as every buildx command: respond() checks it)
        self::assertContains(['docker', 'buildx', 'prune', '--builder', 'site', '--force', '--max-used-space', Builders::CACHE], $this->dockerCommands(), 'Its cache trimmed after the build…');
        self::assertSame([$container], $this->stopped, 'Then its builder stopped: it runs only while it builds.');

        $manager->remove($this->name, false, 'cli', 'darko', static fn (): null => null);

        self::assertSame([$container.'-blog' => Builders::BUILDKIT], $this->builders, 'Its own goes with it, with its cache.');
        self::assertContains(['docker', 'volume', 'rm', '--force', $container.'-state'], $this->dockerCommands());
        self::assertFileDoesNotExist($this->root.'/gate/scopes/'.$this->name->value.'.json', 'Its socket on the gate goes too.');
    }

    public function testABuilderIsStoppedEvenWhenItsBuildFails(): void
    {
        $this->script['docker compose build'] = static fn (array $command): ProcessResult => new ProcessResult(self::strings($command), 1, '', "no space left on device\n");

        try {
            $this->manager()->add($this->request(), 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (\RuntimeException) {
        }

        self::assertSame(['quire-buildkit-'.$this->name->value], $this->stopped);
        self::assertContains(['docker', 'volume', 'rm', '--force', 'quire-buildkit-'.$this->name->value.'-state'], $this->dockerCommands(), 'Then gone with its cache, with the site.');
    }

    public function testASitesDomainsChange(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $this->commands = [];
        $said = [];

        $site = $manager->setDomains($this->name, [new Domain('jane.test'), new Domain('jane.example')], 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        });

        self::assertSame(['jane.test', 'jane.example'], array_map(static fn (Domain $domain): string => $domain->value, $site->domains), 'The first is the main one.');
        self::assertSame(['Recording its domains', 'Writing its settings', 'Starting it again with them (a few seconds offline)', 'Opening its new domains to visitors'], $said);
        self::assertSame(['jane.example' => $this->name->value, 'jane.test' => $this->name->value], $this->frontDoor->all(), 'The new one open, the one it no longer has closed.');
        /** @var array{services: array{php: array{networks: array<string, array{aliases: list<string>}>, environment: array<string, string>}}} $written */
        $written = Yaml::parse((string) file_get_contents($this->paths->site($this->name).'/compose.server.yaml'), Yaml::PARSE_CUSTOM_TAGS);
        self::assertSame(['edge.jane.test.quire.internal', 'edge.jane.example.quire.internal'], $written['services']['php']['networks']['quire-link-'.$this->name->value]['aliases'], 'The front door reaches it by its new names.');
        self::assertSame(['http://jane.test, http://jane.example, php:80', 'https://jane.test'], [$written['services']['php']['environment']['SERVER_NAME'], $written['services']['php']['environment']['DEFAULT_URI']]);
        self::assertSame('jane.test', $this->envValue((string) file_get_contents($this->paths->site($this->name).'/prod.env'), 'SERVER_NAME'));
        self::assertSame(['config', 'up'], array_map(static fn (array $command): string => $command[8], $this->commands()), 'Checked, and started again with them: not built again.');
        self::assertSame(['site.domains', 'succeeded'], [$this->operations->latest()[0]['action'], $this->operations->latest()[0]['status']]);

        $this->commands = [];
        $manager->setDomains($this->name, [new Domain('jane.test'), new Domain('jane.example')], 'cli', 'darko', static fn (): null => null);
        self::assertSame([], $this->commands, 'The same ones: nothing to do.');
    }

    public function testAnotherSitesDomainIsntTaken(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $kim = new SiteName('t'.bin2hex(random_bytes(3)).'-kim');
        $this->registry->add($kim, [new Domain('kim.example')], Site::SHARED_DATABASE, $kim->value);
        $override = (string) file_get_contents($this->paths->site($this->name).'/compose.server.yaml');
        $this->commands = [];

        try {
            $manager->setDomains($this->name, [new Domain('jane.example'), new Domain('kim.example')], 'cli', 'darko', static fn (): null => null);
            self::fail('Kim\'s domain was taken.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('"kim.example" belongs to the site "'.$kim->value.'"', $e->getMessage());
        }

        self::assertSame(['jane.example', 'www.jane.example'], array_map(static fn (Domain $domain): string => $domain->value, $this->registry->get($this->name)->domains ?? []));
        self::assertSame($override, file_get_contents($this->paths->site($this->name).'/compose.server.yaml'));
        self::assertSame(['config', 'up'], array_map(static fn (array $command): string => $command[8], $this->commands()), 'Only started again as it was.');
        self::assertSame('failed', $this->operations->latest()[0]['status']);
    }

    public function testASiteThatDoesntStartWithItsNewDomainsIsPutBack(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $directory = $this->paths->site($this->name);
        $before = [(string) file_get_contents($directory.'/compose.server.yaml'), (string) file_get_contents($directory.'/prod.env')];
        $started = 0;
        $this->script['docker compose up'] = static function (array $command) use (&$started): ProcessResult {
            return 1 === ++$started
                ? new ProcessResult(self::strings($command), 1, '', "container php-1 is unhealthy\n")
                : self::ok($command, "Started\n");
        };

        try {
            $manager->setDomains($this->name, [new Domain('jane.test')], 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('unhealthy', $e->getMessage());
        }

        self::assertSame(2, $started, 'Started again as it was.');
        self::assertSame($before, [(string) file_get_contents($directory.'/compose.server.yaml'), (string) file_get_contents($directory.'/prod.env')]);
        self::assertSame(['jane.example', 'www.jane.example'], array_map(static fn (Domain $domain): string => $domain->value, $this->registry->get($this->name)->domains ?? []));
        self::assertSame([$this->name->value, $this->name->value], array_values($this->frontDoor->all()), 'Its domains stay open, the new one isn\'t.');
        self::assertArrayNotHasKey('jane.test', $this->frontDoor->all());
        self::assertSame('failed', $this->operations->latest()[0]['status']);
    }

    public function testTheFirstAdminGetsTheUsernameAsked(): void
    {
        $manager = $this->manager();
        $request = new SiteRequest($this->name, [new Domain('jane.example')], 'Jane\'s notes', 'jane@example.com', false, '^0.1', adminUsername: 'dpoposki');

        $manager->add($request, 'cli', 'darko', static fn (): null => null);

        $consoles = array_values(array_filter(array_map(static fn (array $command): string => implode(' ', \array_slice($command, 11)), $this->commands), static fn (string $console): bool => str_starts_with($console, 'bin/console quire:')));
        $install = array_search('bin/console quire:install --no-interaction --admin-email=jane@example.com --title=Jane\'s notes', $consoles, true);
        self::assertIsInt($install);
        self::assertSame('bin/console quire:user:update jane@example.com --username=dpoposki --no-interaction', $consoles[$install + 1] ?? null, 'Right after the install.');

        try {
            new SiteRequest($this->name, [new Domain('jane.example')], 'Jane', 'jane@example.com', false, '^0.1', adminUsername: 'Darko P');
            self::fail('A username Quire refuses was taken.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('isn\'t a username', $e->getMessage());
        }
    }

    public function testASitesCommandRunsLoggedWithoutItsArguments(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $this->commands = [];
        $printed = '';

        $code = $manager->console($this->name, ['quire:user:create', 'kim@example.com', '--password=Secret123'], 'cli', 'darko', static function (string $chunk) use (&$printed): void {
            $printed .= $chunk;
        });

        self::assertSame(0, $code);
        $consoles = array_map(static fn (array $command): array => \array_slice($command, 11), $this->commands());
        self::assertSame([['bin/console', 'quire:user:create', 'kim@example.com', '--password=Secret123', '--no-interaction']], $consoles, 'In its web container, without questions.');
        $latest = $this->operations->latest()[0];
        self::assertSame(['site.console', 'succeeded'], [$latest['action'], $latest['status']]);
        $parameters = $this->connection->fetchOne(\sprintf('SELECT parameters FROM %s.operation WHERE id = ?', $this->schema), [$latest['id']]);
        self::assertIsString($parameters);
        self::assertStringContainsString('quire:user:create', $parameters, 'Which command.');
        self::assertStringNotContainsString('Secret123', $parameters.json_encode($this->operations->lines($latest['id'])), 'Not its arguments.');

        try {
            $manager->console($this->name, ['--env=dev'], 'cli', 'darko', static fn (): null => null);
            self::fail('An option was taken for a command.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Name the site\'s command first', $e->getMessage());
        }
    }

    public function testASitesMailerChangesWithoutItsValueLogged(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        self::assertSame('smtp://mailer:25', $manager->mailer($this->name), 'The server\'s, when it was added.');
        $this->commands = [];

        $manager->setMailer($this->name, 'smtp://token:token@smtp.postmarkapp.com:587', 'own', 'cli', 'darko', static fn (): null => null);

        self::assertSame('smtp://token:token@smtp.postmarkapp.com:587', $manager->mailer($this->name));
        self::assertSame($this->name->value, $this->envValue((string) file_get_contents($this->paths->site($this->name).'/prod.env'), 'COMPOSE_PROJECT_NAME'), 'The rest of its settings kept.');
        self::assertSame(0o600, fileperms($this->paths->site($this->name).'/prod.env') & 0o777);
        self::assertSame(['config', 'up'], array_map(static fn (array $command): string => $command[8], $this->commands()), 'Started again with it.');
        $latest = $this->operations->latest()[0];
        self::assertSame(['site.mail', 'succeeded'], [$latest['action'], $latest['status']]);
        self::assertStringNotContainsString('token', (string) json_encode([$latest, $this->operations->lines($latest['id'])]), 'Never its value.');

        $this->commands = [];
        $manager->setMailer($this->name, 'smtp://token:token@smtp.postmarkapp.com:587', 'own', 'cli', 'darko', static fn (): null => null);
        self::assertSame([], $this->commands, 'The same one: nothing to do.');
    }

    public function testASiteThatDoesntStartWithItsNewMailerIsPutBack(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $before = (string) file_get_contents($this->paths->site($this->name).'/prod.env');
        $started = 0;
        $this->script['docker compose up'] = static function (array $command) use (&$started): ProcessResult {
            return 1 === ++$started
                ? new ProcessResult(self::strings($command), 1, '', "container php-1 is unhealthy\n")
                : self::ok($command, "Started\n");
        };

        try {
            $manager->setMailer($this->name, '', 'none', 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('unhealthy', $e->getMessage());
        }

        self::assertSame(2, $started, 'Started again as it was.');
        self::assertSame($before, file_get_contents($this->paths->site($this->name).'/prod.env'));
        self::assertSame('failed', $this->operations->latest()[0]['status']);
    }

    public function testARemovedSiteComesBackWithItsDataAndDomains(): void
    {
        $this->skeletonWithItsFiles();
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);

        try {
            $manager->restoreRemoved($this->name, [], 'cli', 'darko', static fn (): null => null);
            self::fail('A running site was brought back.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('isn\'t removed: it\'s running', $e->getMessage());
        }

        $final = $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
        $this->commands = [];
        // The site itself, brought back: no original beside it, so it keeps its analytics and its bucket.
        $this->about(['extensions' => [['id' => 'quire-analytics', 'package' => 'quire/analytics', 'status' => 'enabled']], 'storage' => [['name' => 'photos', 'adapter' => 's3', 'public' => true, 'location' => 's3: jane-files', 'in_use' => true]]]);

        $restored = $manager->restoreRemoved($this->name, [], 'cli', 'darko', static fn (): null => null);
        self::assertNotContains('quire:settings:clear', $this->consoles(), 'Its analytics as it was.');

        self::assertSame(Site::RUNNING, $restored['site']->status);
        self::assertSame(['jane.example', 'www.jane.example'], array_map(static fn (Domain $domain): string => $domain->value, $restored['site']->domains), 'As it had them, the main one first.');
        self::assertSame($final, $restored['backup']);
        self::assertDirectoryExists($restored['folder'], 'Its archive stays: it can be brought back again.');
        self::assertFileExists($this->paths->site($this->name).'/composer.json', 'Its code, from its folder.');
        self::assertContains('quire:restore', $this->consoles(), 'Its data, from its final backup.');
        self::assertSame(['site.restore_as_new', 'succeeded'], [$this->operations->latest()[0]['action'], $this->operations->latest()[0]['status']]);
    }

    /**
     * A removed site's domains, read back from the override in its folder: its php's SERVER_NAME (every
     * release has it), else its names on its link, of 0.6 ("edge.<domain>…") or before.
     */
    public function testARemovedSitesDomainsAreReadFromItsOverrideOfAnyRelease(): void
    {
        $folder = $this->root.'/removed-jane';
        $read = function (string $override) use ($folder): array {
            new Filesystem()->dumpFile($folder.'/compose.server.yaml', $override);
            /** @var list<Domain> $domains */
            $domains = new \ReflectionMethod(SiteManager::class, 'domainsInFolder')->invoke($this->manager(), $folder);

            return array_map(static fn (Domain $domain): string => $domain->value, $domains);
        };
        $php = static fn (string $environment, string $aliases): string => "services:\n  php:\n    environment:\n{$environment}    networks:\n      quire-link-jane:\n        aliases: [{$aliases}]\n";

        // A domain that starts with "edge.": only SERVER_NAME says it unambiguously.
        self::assertSame(['edge.jane.example', 'www.jane.example'], $read($php("      SERVER_NAME: 'http://edge.jane.example, http://www.jane.example, php:80'\n", 'edge.edge.jane.example.quire.internal, edge.jane.example.quire.internal, edge.www.jane.example.quire.internal, www.jane.example.quire.internal')));
        self::assertSame(['jane.example', 'www.jane.example'], $read($php("      DEFAULT_URI: 'https://jane.example'\n", 'jane.example.quire.internal, www.jane.example.quire.internal')), 'Before 0.6, by its names.');
        self::assertSame(['jane.example', 'www.jane.example'], $read($php("      DEFAULT_URI: 'https://jane.example'\n", 'edge.jane.example.quire.internal, jane.example.quire.internal, edge.www.jane.example.quire.internal')), 'From 0.6, either name.');
    }

    public function testARemovedSiteWithoutItsFinalBackupOrFromGitIsntBroughtBack(): void
    {
        $this->skeletonWithItsFiles();
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $manager->remove($this->name, false, 'cli', 'darko', static fn (): null => null);

        try {
            $manager->restoreRemoved($this->name, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It was brought back without its data.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('was removed without a final backup: its data is gone', $e->getMessage());
        }

        // A Git mode site's folder has its repository: it comes from there
        $archives = glob($this->paths->sites().'/.removed/'.$this->name->value.'-*');
        $archive = false === $archives ? '' : ($archives[0] ?? '');
        mkdir($archive.'/.git');
        new Filesystem()->dumpFile($this->paths->backups($this->name).'/final-20261104-120000.tar', 'backup');

        $this->expectExceptionMessageIsOrContains('followed a Git repository: add it from there');
        $manager->restoreRemoved($this->name, [], 'cli', 'darko', static fn (): null => null);
    }

    public function testOnlyThatSitesArchiveIsTaken(): void
    {
        // jane-blog's archive is no archive of jane's
        $other = new SiteName($this->name->value.'-blog');
        $this->registry->add($this->name, [new Domain('jane.example')], Site::SHARED_DATABASE, $this->name->value);
        $this->registry->setStatus($this->name, Site::REMOVED);
        new Filesystem()->mkdir($this->paths->sites().'/.removed/'.$other->value.'-20261104-120000');
        new Filesystem()->dumpFile($this->paths->backups($this->name).'/final-20261104-120000.tar', 'backup');

        $this->expectExceptionMessageIsOrContains('folder isn\'t in');
        $this->manager()->restoreRemoved($this->name, [], 'cli', 'darko', static fn (): null => null);
    }

    public function testRemovingASiteBacksItUpFirstAndKeepsItsFolder(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $this->commands = [];

        $backup = $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);

        self::assertNotNull($backup);
        self::assertStringStartsWith($this->paths->backups($this->name).'/final-', $backup);
        self::assertSame('0600', substr(\sprintf('%o', fileperms($backup)), -4));
        $commands = $this->commands();
        // quire:backup, its manifest read, copied out, removed in the site: before anything is stopped
        self::assertSame(['exec', 'exec', 'cp', 'exec', 'down'], array_map(static fn (array $command): string => $command[8] ?? '', $commands), 'Backed up before anything is stopped.');
        // The rest of its database too, as its own role, beside its backup
        $dump = array_first(array_filter($this->dockerCommands(), static fn (array $command): bool => \in_array('pg_dump', $command, true))) ?? [];
        self::assertContains('--username='.$this->name->databaseIdentifier(), $dump, 'As the site\'s own role.');
        self::assertContains('--exclude-schema=quire', $dump, 'quire:backup has Quire\'s own schema.');
        self::assertSame([$this->name->databaseIdentifier()], \array_slice($dump, -1));
        $kept = substr($backup, 0, -4).'.database.dump';
        self::assertSame('the site\'s own tables', file_get_contents($kept));
        self::assertSame('0600', substr(\sprintf('%o', fileperms($kept)), -4));
        self::assertContains('--volumes', $commands[4] ?? []);
        self::assertSame([], $this->frontDoor->all());
        self::assertFalse($this->databases->exists($this->name));
        self::assertFileDoesNotExist($this->paths->site($this->name));
        $archived = glob($this->paths->sites().'/.removed/'.$this->name->value.'-*');
        self::assertCount(1, false === $archived ? [] : $archived, 'Its folder is archived, not deleted.');
        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status);
    }

    public function testASiteThatCantBeBackedUpIsntRemoved(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => new ProcessResult(self::strings($command), 1, '', 'service "php" is not running');

        try {
            $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
            self::fail('It was removed without a backup.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Backing up the site failed', $e->getMessage());
        }

        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
        self::assertCount(2, $this->frontDoor->all(), 'Still open.');
        self::assertTrue($this->databases->exists($this->name));
        self::assertFileExists($this->paths->site($this->name).'/prod.env');
    }

    public function testASiteWhoseBackupIsIncompleteIsntRemoved(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        // Written, without a stored file it couldn't copy (quire:backup's exit 3)
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => 'quire:backup' === ($command[12] ?? '')
            ? new ProcessResult(self::strings($command), 3, " [WARNING] 1 stored file(s) were missing, so the backup has no good copy of them:\n           media:ab/cd.jpg\n", '')
            : self::ok($command, '');

        try {
            $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
            self::fail('It was removed without all of its data.');
        } catch (IncompleteBackup $e) {
            self::assertStringContainsString('a site is removed only with all of its data kept (--skip-backup removes it anyway, and this backup stays)', $e->getMessage());
            self::assertStringContainsString('media:ab/cd.jpg', $e->getMessage());
            self::assertFileExists($e->backup->file, 'Kept, as it said.');
            self::assertStringContainsString('media:ab/cd.jpg', (string) file_get_contents(\Quire\Server\Backup\SiteBackup::marker($e->backup->file)), 'Marked beside it, for pruning and listings.');
            self::assertSame('0600', substr(\sprintf('%o', fileperms(\Quire\Server\Backup\SiteBackup::marker($e->backup->file))), -4));
        }

        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
        self::assertCount(2, $this->frontDoor->all(), 'Still open.');
        self::assertTrue($this->databases->exists($this->name));
    }

    public function testAnIncompleteBackupIsMarkedBeforeItIsThere(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $marked = null;
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => match (true) {
            'quire:backup' === ($command[12] ?? '') => new ProcessResult(self::strings($command), 3, " [WARNING] 1 stored file(s) were missing:\n           media:ab/cd.jpg\n", ''),
            // The step after the backup, stopped: as the server dying there would
            \in_array('pg_dump', $command, true) => new ProcessResult(self::strings($command), 137, '', 'Killed'),
            default => self::ok($command, ''),
        };
        $copy = $this->script['docker compose cp'];
        $this->script['docker compose cp'] = function (array $command) use ($copy, &$marked): ProcessResult {
            $marked = glob($this->paths->backups($this->name).'/*.incomplete');

            return $copy(self::strings($command));
        };

        try {
            $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
            self::fail('It was removed.');
        } catch (\RuntimeException) {
        }

        self::assertNotEmpty($marked, 'Marked before the backup was copied out.');
        $backups = glob($this->paths->backups($this->name).'/final-*.tar');
        self::assertCount(1, false === $backups ? [] : $backups);
        self::assertFileExists(\Quire\Server\Backup\SiteBackup::marker($backups[0] ?? ''), 'What\'s left is marked incomplete: never taken for a complete one.');
    }

    public function testAnIncompleteBackupSaysWhatItsManifestSays(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $read = [];
        $this->script['docker compose exec'] = static function (array $command) use (&$read): ProcessResult {
            if ('tar' === ($command[11] ?? '')) {
                $read[] = \array_slice($command, 11);

                return self::ok($command, (string) json_encode(['complete' => false, 'absent' => [['file' => 'media:ab/cd.jpg', 'reason' => 'missing'], ['file' => "media:ef/\e[2J01.pdf", 'reason' => 'damaged']]]));
            }

            // Its wording changed: what it prints is for people, not the server.
            return 'quire:backup' === ($command[12] ?? '') ? new ProcessResult(self::strings($command), 3, "Some words.\n", '') : self::ok($command, '');
        };

        try {
            $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
            self::fail('It was removed.');
        } catch (IncompleteBackup $e) {
            self::assertSame("media:ab/cd.jpg (missing)\nmedia:ef/?[2J01.pdf (damaged)", $e->backup->absent);
            self::assertSame("media:ab/cd.jpg (missing)\nmedia:ef/?[2J01.pdf (damaged)\n", file_get_contents(\Quire\Server\Backup\SiteBackup::marker($e->backup->file)));
        }

        self::assertCount(1, $read);
        self::assertSame(['tar', '-xOf'], \array_slice($read[0], 0, 2));
        self::assertSame('manifest.json', $read[0][3], 'Only its manifest is read, in the site\'s container.');
    }

    public function testABackupItsManifestCallsIncompleteIsIncompleteThoughItExitedWith0(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => 'tar' === ($command[11] ?? '')
            ? self::ok($command, '{"complete": false, "absent": [{"file": "media:ab/cd.jpg", "reason": "missing"}]}')
            : self::ok($command, '');

        $this->expectException(IncompleteBackup::class);
        $this->expectExceptionMessageIsOrContains('media:ab/cd.jpg (missing)');
        $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
    }

    public function testAnIncompleteBackupWhoseManifestCantBeReadSaysWhatQuireBackupSaid(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => match (true) {
            'tar' === ($command[11] ?? '') => new ProcessResult(self::strings($command), 2, '', 'tar: manifest.json: Not found in archive'),
            'quire:backup' === ($command[12] ?? '') => new ProcessResult(self::strings($command), 3, " [WARNING] media:ab/cd.jpg\e]0;x\n", ''),
            default => self::ok($command, ''),
        };

        try {
            $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
            self::fail('It was removed.');
        } catch (IncompleteBackup $e) {
            self::assertSame("Its manifest doesn't say which files (it couldn't be read from the backup); quire:backup said:\n[WARNING] media:ab/cd.jpg?]0;x", $e->backup->absent, 'Still incomplete: its exit code says so.');
        }
    }

    public function testACompleteBackupWhoseManifestCantBeReadIsComplete(): void
    {
        // Server contract 1 (Quire before 0.3): exit 0 means complete, its manifest says nothing.
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => 'tar' === ($command[11] ?? '')
            ? self::ok($command, '{"format": 1}')
            : self::ok($command, '');

        self::assertNotNull($manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null));
        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status);
    }

    public function testABackupThatCantBeCopiedOutLeavesNoMark(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => 'quire:backup' === ($command[12] ?? '')
            ? new ProcessResult(self::strings($command), 3, " [WARNING] 1 stored file(s) were missing:\n           media:ab/cd.jpg\n", '')
            : self::ok($command, '');
        $this->script['docker compose cp'] = static fn (array $command): ProcessResult => new ProcessResult(self::strings($command), 1, '', 'No space left on device');

        try {
            $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
            self::fail('It was removed.');
        } catch (\RuntimeException) {
        }

        $left = glob($this->paths->backups($this->name).'/*');
        self::assertSame([], false === $left ? [] : $left, 'No mark of a backup that isn\'t there.');
    }

    public function testABackupThatIsALinkIsntTaken(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        // The site's container made its backup a link to another site's secrets, which Docker copies as one.
        $secrets = $this->paths->site(new SiteName('other')).'/prod.env';
        new Filesystem()->dumpFile($secrets, 'POSTGRES_PASSWORD=the other site\'s');
        $this->script['docker compose cp'] = static function (array $command) use ($secrets): ProcessResult {
            self::assertSame('--follow-link', $command[9], 'Followed in the container, among its own files.');
            symlink($secrets, self::argument($command, 11));

            return self::ok($command, '');
        };

        try {
            $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
            self::fail('It was removed with a link for a backup.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('isn\'t a plain file', $e->getMessage());
        }

        $kept = glob($this->paths->backups($this->name).'/{,.}*', \GLOB_BRACE);
        self::assertSame([], array_filter(false === $kept ? [] : $kept, static fn (string $file): bool => !\in_array(basename($file), ['.', '..'], true)), 'Nothing of it kept.');
        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
    }

    public function testABackupCutShortLeavesNothingThatStopsTheNext(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $this->commands = [];
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => 'quire:backup' === ($command[12] ?? '')
            ? new ProcessResult(self::strings($command), 1, '', 'No space left on device')
            : self::ok($command, '');

        try {
            $manager->remove($this->name, true, 'cli', 'darko', static fn (): null => null);
            self::fail('It was removed without a backup.');
        } catch (\RuntimeException) {
        }

        $exec = array_values(array_filter($this->commands(), static fn (array $command): bool => 'exec' === ($command[8] ?? '')));
        $file = $exec[0][13] ?? '';
        self::assertMatchesRegularExpression('#^/tmp/quire-final-backup-[0-9a-f]{12}\.tar\z#', $file, 'A name of its own: one left by an earlier backup is never in the way.');
        self::assertSame(['rm', '-f', $file], \array_slice($exec[1] ?? [], 11), 'Removed even though the backup failed.');
    }

    public function testASiteWhoseAddWasCutShortBeforeItsFolderCanBeRemoved(): void
    {
        // The agent stopped right after recording it: no folder, no database, its name and domains taken
        $this->registry->add($this->name, $this->request()->domains, Site::SHARED_DATABASE, $this->name->value);

        $this->manager()->remove($this->name, true, 'cli', 'darko', static fn (): null => null);

        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status);
        self::assertContains('Its folder isn\'t there: nothing to back up', $this->operations->lines($this->operations->latest()[0]['id']));
        self::assertSame([], $this->commands(), 'Nothing to stop.');
    }

    public function testABackupWhoseQuireKeepsANewerServerContractIsntRestoredAsANewSite(): void
    {
        [$code, $backup] = $this->backedUpSite();
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => match ($command[12] ?? '') {
            'quire:about' => self::ok($command, (string) json_encode(['contract' => ReleaseCheck::CONTRACT + 1])),
            default => self::ok($command, ''),
        };

        try {
            $this->manager()->restoreAsNew($this->name, $this->request()->domains, $code, $backup, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It was restored.');
        } catch (ContractNotKept) {
        }

        self::assertNotContains('quire:restore', $this->consoles(), 'Its backup is never read by a server that doesn\'t know it.');
        self::assertFalse($this->databases->exists($this->name));
        self::assertSame([], $this->frontDoor->all());
        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status);
    }

    public function testSitesLeftBeingCreatedAreRemovedAtTheAgentsStart(): void
    {
        $manager = $this->manager();
        $manager->add($this->request(), 'cli', 'darko', static fn (): null => null);
        $unfinished = new SiteName('t'.bin2hex(random_bytes(3)).'-kate');
        $this->registry->add($unfinished, [new Domain('kate.example')], Site::SHARED_DATABASE, $unfinished->value);

        self::assertSame([$unfinished->value], $manager->removeUnfinished());
        self::assertSame(Site::REMOVED, $this->registry->get($unfinished)?->status);
        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status, 'A site that runs is left alone.');
    }

    public function testAdoptingASiteThatRunsAlready(): void
    {
        $original = $this->siteInstalledByHand();
        $said = [];

        $site = $this->manager()->adopt($this->name, [], 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        });

        self::assertSame([Site::RUNNING, Site::OWN_DATABASE, $this->name->value], [$site->status, $site->databaseMode, $site->project]);
        self::assertSame(['jane.example', 'www.jane.example'], array_map(static fn (Domain $domain): string => $domain->value, $site->domains), 'From its SERVER_NAME.');
        self::assertSame(['Recording the site', 'Backing it up, as it is', 'Changing its settings (a copy of them is kept)', 'Checking and building it (a few minutes; it keeps running meanwhile)', 'Moving it behind the front door (a few seconds offline)', 'Opening it to visitors'], $said);
        // Backed up before anything changes (its manifest read before it's copied out); built before it's
        // stopped; the policy checked before both; the contract its code keeps asked before it's opened.
        self::assertSame(['exec', 'exec', 'cp', 'exec', 'exec', 'cp', 'exec', 'config', 'build', 'config', 'up', 'exec', 'cp'], array_map(static fn (array $command): string => $command[8] ?? '', $this->commands()));
        self::assertFileExists($this->paths->site($this->name).'/composer.lock', 'Its versions recorded.');
        $backups = glob($this->paths->backups($this->name).'/before-server-*.tar');
        self::assertCount(1, false === $backups ? [] : $backups, 'Backed up as it was.');
        self::assertSame([$this->name->value, $this->name->value], array_values($this->frontDoor->all()));
        self::assertFalse($this->databases->exists($this->name), 'Its database stays its own: nothing on the server\'s.');

        $directory = $this->paths->site($this->name);
        self::assertSame($original, file_get_contents($directory.'/prod.env.before-server'), 'Its settings, as they were.');
        self::assertSame('0600', substr(\sprintf('%o', fileperms($directory.'/prod.env.before-server')), -4));
        self::assertSame('0600', substr(\sprintf('%o', fileperms($directory.'/prod.env')), -4));
        self::assertSame(str_replace(
            "COMPOSE_FILE=compose.yaml:compose.prod.yaml\n",
            "COMPOSE_FILE='compose.yaml:compose.prod.yaml:compose.server.yaml'\n",
            $original,
        )."COMPOSE_PROJECT_NAME='{$this->name->value}'\n", file_get_contents($directory.'/prod.env'), 'Two lines changed, every other kept.');
        self::assertSame("services: {}\n", file_get_contents($directory.'/compose.yaml'), 'Its own files untouched.');

        $override = (string) file_get_contents($directory.'/compose.server.yaml');
        self::assertStringNotContainsString('quire-data', $override, 'Not on the server\'s PostgreSQL network.');
        self::assertStringNotContainsString('own-database', $override, 'Its PostgreSQL keeps running.');
        $written = Yaml::parse($override, Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($written);
        self::assertIsArray($written['services'] ?? null);
        foreach (['php', 'worker', 'database'] as $service) {
            self::assertIsArray($written['services'][$service] ?? null);
            self::assertSame('unless-stopped', $written['services'][$service]['restart'] ?? null, $service.' comes back after a reboot, its own PostgreSQL too.');
        }

        $operation = $this->operations->latest()[0];
        self::assertSame(['site.adopt', 'succeeded'], [$operation['action'], $operation['status']]);
        $log = implode("\n", $this->operations->lines($operation['id']));
        self::assertStringNotContainsString('Adm1nAppSecretValue', $log, 'Its secrets never reach the log.');
        self::assertStringNotContainsString('Pg0wnDatabasePassword', $log);
    }

    public function testAFailedAdoptionPutsTheSiteBackAsItWas(): void
    {
        $original = $this->siteInstalledByHand();
        $started = 0;
        $this->script['docker compose up'] = static function (array $command) use (&$started): ProcessResult {
            // Behind the front door it doesn't start; as it was, it does.
            return 1 === ++$started
                ? new ProcessResult(self::strings($command), 1, '', "container jane-php-1 is unhealthy\n")
                : self::ok($command, "Started\n");
        };

        try {
            $this->manager()->adopt($this->name, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('unhealthy', $e->getMessage());
        }

        $directory = $this->paths->site($this->name);
        $restart = array_last(array_values(array_filter($this->commands, static fn (array $command): bool => 'compose' === ($command[1] ?? null)))) ?? [];
        self::assertSame(['up', $directory.'/prod.env.before-server'], [$restart[8] ?? '', $restart[5] ?? ''], 'Started again with the settings it had.');
        self::assertContains('--no-build', $restart, 'With the image it had, unchecked: nothing new.');
        self::assertSame($original, file_get_contents($directory.'/prod.env'));
        self::assertFileDoesNotExist($directory.'/compose.server.yaml');
        self::assertSame([], $this->frontDoor->all());
        self::assertNull(new SiteNetworks($this->connection, $this->schema)->find($this->name), 'Its addresses are free again.');
        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status, 'Not a site of the server: it can be adopted again.');
        self::assertSame('failed', $this->operations->latest()[0]['status']);
        self::assertFileExists($directory.'/compose.yaml', 'Its folder stays where it is.');
        self::assertArrayNotHasKey('quire-buildkit-'.$this->name->value, $this->builders, 'The builder made for it goes.');
    }

    public function testASiteWhoseQuireKeepsANewerServerContractIsntAdoptedButPutBack(): void
    {
        $original = $this->siteInstalledByHand();
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => match ($command[12] ?? '') {
            'quire:about' => self::ok($command, (string) json_encode(['contract' => ReleaseCheck::CONTRACT + 1])),
            default => self::ok($command, ''),
        };

        try {
            $this->manager()->adopt($this->name, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It was adopted.');
        } catch (ContractNotKept) {
        }

        self::assertSame($original, file_get_contents($this->paths->site($this->name).'/prod.env'), 'Running as it was.');
        self::assertSame([], $this->frontDoor->all());
        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status);
    }

    public function testAHostileSiteIsNeverStartedBehindTheFrontDoor(): void
    {
        $original = $this->siteInstalledByHand();
        $this->script['docker compose config'] = fn (array $command): ProcessResult => self::ok($command, json_encode(array_replace_recursive($this->config(), ['services' => ['database' => ['volumes' => [['type' => 'bind', 'source' => '/', 'target' => '/host']]]]]), \JSON_THROW_ON_ERROR));

        try {
            $this->manager()->adopt($this->name, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It wasn\'t refused.');
        } catch (PolicyViolation $e) {
            self::assertStringContainsString('database', $e->getMessage());
        }

        self::assertNotContains('build', array_map(static fn (array $command): string => $command[8] ?? '', $this->commands));
        self::assertSame($original, file_get_contents($this->paths->site($this->name).'/prod.env'));
        self::assertSame([], $this->frontDoor->all());
    }

    public function testOnlyAProductionSiteNotYetAdoptedCanBe(): void
    {
        $manager = $this->manager();

        foreach ([
            'no prod.env' => [static fn (string $directory): bool => unlink($directory.'/prod.env'), 'has no prod.env'],
            'adopted already' => [static fn (string $directory): int|false => file_put_contents($directory.'/compose.server.yaml', ''), 'has a compose.server.yaml already'],
            'no domains' => [static fn (string $directory): int|false => file_put_contents($directory.'/prod.env', "APP_SECRET=x\n"), 'pass them with --domain'],
            'a foreign project' => [static fn (string $directory): int|false => file_put_contents($directory.'/prod.env', "SERVER_NAME=jane.example\nCOMPOSE_PROJECT_NAME='Jane Site'\n"), 'isn\'t one this server can manage'],
            // It would own the server's containers, and PostgreSQL's data with every site's database.
            'the server\'s own project' => [static fn (string $directory): int|false => file_put_contents($directory.'/prod.env', "SERVER_NAME=jane.example\nCOMPOSE_PROJECT_NAME=quire-server\n"), 'is reserved for the server itself'],
            // "jane_" would be the start of its names and of project "jane_db"'s
            'a project with "_"' => [static fn (string $directory): int|false => file_put_contents($directory.'/prod.env', "SERVER_NAME=jane.example\nCOMPOSE_PROJECT_NAME=jane_db\n"), 'isn\'t a site name'],
        ] as $case => [$change, $message]) {
            new Filesystem()->remove($this->paths->site($this->name));
            $this->siteInstalledByHand();
            $change($this->paths->site($this->name));

            try {
                $manager->adopt($this->name, [], 'cli', 'darko', static fn (): null => null);
                self::fail($case.': it was adopted.');
            } catch (\DomainException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $case);
            }
        }

        self::assertSame([], $this->commands, 'Nothing was run.');
        self::assertNull($this->registry->get($this->name));
    }

    public function testTheDomainsOfAServerName(): void
    {
        self::assertSame(['jane.example', 'www.jane.example', 'xn--bcher-kva.example'], array_map(
            static fn (Domain $domain): string => $domain->value,
            SiteManager::domainsOf('https://jane.example, www.jane.example:443, jane.example, Bücher.example, php:80, :80, localhost'),
        ));
    }

    /**
     * A site installed from the skeleton by hand, as docs/docker.md says: its prod.env as a person wrote it.
     *
     * @return string Its prod.env
     */
    private function siteInstalledByHand(): string
    {
        $directory = $this->paths->site($this->name);
        mkdir($directory, 0o755, true);
        file_put_contents($directory.'/compose.yaml', "services: {}\n");
        file_put_contents($directory.'/compose.prod.yaml', "services: {}\n");
        $env = "# My site\nCOMPOSE_FILE=compose.yaml:compose.prod.yaml\nSERVER_NAME=jane.example, www.jane.example\nAPP_SECRET=Adm1nAppSecretValue\nPOSTGRES_PASSWORD=Pg0wnDatabasePassword\nMAILER_DSN=\n";
        file_put_contents($directory.'/prod.env', $env);
        chmod($directory.'/prod.env', 0o600);
        $this->ownDatabase = true;

        return $env;
    }

    /**
     * @return list<list<string>> The commands run, so far
     */
    private function commands(): array
    {
        return array_values(array_filter($this->commands, static fn (array $command): bool => 'compose' === ($command[1] ?? null)));
    }

    /**
     * @return list<list<string>> The Docker commands that aren't Compose's (the server's PostgreSQL)
     */
    private function dockerCommands(): array
    {
        return array_values(array_filter($this->commands, static fn (array $command): bool => 'docker' === $command[0] && 'compose' !== ($command[1] ?? null)));
    }

    private function assertNothingLeft(): void
    {
        self::assertSame(Site::REMOVED, $this->registry->get($this->name)?->status, 'Recorded as removed: name and domains free.');
        self::assertSame([], $this->registry->servedDomains());
        self::assertSame([], $this->frontDoor->all(), 'Nothing opened.');
        self::assertFalse($this->databases->exists($this->name), 'Its database dropped.');
        self::assertFileDoesNotExist($this->paths->site($this->name));
        self::assertArrayNotHasKey('quire-buildkit-'.$this->name->value, $this->builders, 'Its builder and its cache gone.');
        self::assertFileDoesNotExist($this->root.'/gate/scopes/'.$this->name->value.'.json', 'Its socket on the gate too.');
    }

    private function manager(bool $checksCode = false, ?\Quire\Server\Host\Memory $memory = null, string $mailer = 'smtp://mailer:25'): SiteManager
    {
        $runner = new readonly class($this) implements ProcessRunner {
            public function __construct(private SiteManagerTest $test)
            {
            }

            #[\Override]
            public function run(array $command, array $env = [], ?string $directory = null, float $timeout = 600, ?\Closure $output = null, ?string $input = null, ?string $inputFile = null): ProcessResult
            {
                $result = $this->test->respond($command, $env);

                if ($output instanceof \Closure) {
                    $output($result->output.$result->errorOutput);
                }

                return $result;
            }
        };

        return new SiteManager(
            $this->registry,
            $this->operations,
            new SiteLock($this->connection, $this->schema),
            new SkeletonInstaller($runner),
            $this->databases,
            new SiteFiles(),
            $compose = new Compose($runner, new ComposePolicy(), new ComposeFiles(), new RuntimeImages($runner, new RuntimeFloors($this->connection, $this->schema)), new RuntimeBuilds($this->connection, $this->schema), GateFixture::gate($runner, $this->root, $this->name->value, 'kim', 'old-site'), GateFixture::builders($runner, $this->root), $checksCode ? new \Quire\Server\Update\CodeCheck(new \Quire\Server\Release\QuireFeed(new \Quire\Server\Release\GitHubReleases($runner))) : null, retrySeconds: 0.0),
            $this->frontDoor,
            $this->paths,
            new Git($runner, $keys = new DeployKeys($runner, $this->paths), new \Quire\Server\Git\GitHosts(resolve: static fn (): array => ['140.82.121.4'])),
            new SiteGit($this->connection, $this->schema),
            $keys,
            new SiteDatabaseDumps($runner, $compose, GateFixture::TRUSTED),
            GateFixture::links($runner, $this->connection, $this->schema),
            new SiteNetworks($this->connection, $this->schema),
            $mailer,
            memory: $memory,
        );
    }

    /**
     * @param list<string>                $command
     * @param array<string, string|false> $env
     *
     * @internal Called by the scripted runner
     */
    public function respond(array $command, array $env): ProcessResult
    {
        $this->commands[] = $command;

        // Every Docker command goes through the gate: a site's on its own socket (but putting an adopted
        // site back as it was), the agent's own on the trusted one.
        if ('docker' === $command[0]) {
            // A one-off container left by a restore cut short is removed on the site's own socket too
            $site = ('compose' === $command[1] && !str_ends_with($command[5], '.before-server')) || 'buildx' === $command[1] || ('rm' === $command[2] && str_ends_with(end($command), '-oneoff'));
            self::assertTrue($site ? GateFixture::isSite($env, $this->root, $this->name->value) : GateFixture::TRUSTED === ($env['DOCKER_HOST'] ?? null), implode(' ', $command));
        }

        // Compose's, with nothing inherited choosing its files.
        if ('docker' === $command[0] && 'compose' === $command[1]) {
            self::assertFalse($env['COMPOSE_FILE'] ?? null);
            // Its own settings, or (putting an adopted site back) the copy of those it had before.
            self::assertContains($command[5], [$this->paths->site($this->name).'/prod.env', $this->paths->site($this->name).'/prod.env.before-server']);
            self::assertSame(['--project-directory', $this->paths->site($this->name), '--env-file', $command[5], '--project-name', $this->name->value], \array_slice($command, 2, 6));
        }

        // A one-off container (a restore's): removed after, none of the service's network aliases (the
        // front door mustn't reach it), nothing else started for it. It answers as the service would.
        if ('docker' === $command[0] && 'compose' === $command[1] && 'run' === $command[8] && !isset($this->script['docker compose run'])) {
            self::assertSame(['--rm', '--no-deps', '-T', '--name', $this->name->value.'-php-oneoff'], \array_slice($command, 9, 5));
            self::assertNotContains('--use-aliases', $command);
            self::assertNotContains('--service-ports', $command);

            return ($this->script['docker compose exec'])(self::asExec($command));
        }

        $key = match (true) {
            'docker' === $command[0] && 'compose' === $command[1] => 'docker compose '.$command[8],
            'docker' === $command[0] => 'docker '.$command[1].' '.$command[2],
            default => $command[0].' '.$command[1],
        };

        return ($this->script[$key] ?? throw new \LogicException('Unexpected command: '.implode(' ', $command)))($command);
    }

    /**
     * A site's folder and its quire:backup file, as a backup off the server has them.
     *
     * @return array{string, string}
     */
    private function backedUpSite(): array
    {
        $code = $this->root.'/restored/srv/quire/sites/old-site';
        $filesystem = new Filesystem();

        foreach ([
            'compose.yaml' => 'services: {}',
            'compose.prod.yaml' => 'services: {}',
            'composer.json' => '{"require": {"quire/core": "^0.1"}}',
            'composer.lock' => '{"packages": []}',
            'src/Kernel.php' => '<?php // the site\'s own code',
            'prod.env' => "COMPOSE_FILE='compose.yaml:../elsewhere.yaml'\nAPP_SECRET='the-old-secret'\nQUIRE_DATABASE_PASSWORD='the-old-password'\n# Its owner's own\nMAILER_DSN='smtp://mail.example.com:587'\nQUIRE_STORAGE_BUCKET='jane-files'\n",
            'prod.env.before-server' => "APP_SECRET='the-old-secret'\n",
            'compose.server.yaml' => '# old-site',
        ] as $path => $content) {
            $filesystem->dumpFile($code.'/'.$path, $content);
        }

        $backup = $this->root.'/restored/srv/quire/backups/old-site/off-server.tar';
        $filesystem->dumpFile($backup, 'backup');

        return [$code, $backup];
    }

    /**
     * What the restored site's quire:about says, over a site with no extension on its own disks; and
     * what quire:settings:clear and quire:settings:set answer (null: done).
     *
     * @param array<string, mixed> $about
     */
    private function about(array $about, ?string $settings = null, ?string $clear = null): void
    {
        $report = (string) json_encode([...['contract' => 1, 'extensions' => [], 'storage' => []], ...$about]);
        $this->script['docker compose exec'] = static fn (array $command): ProcessResult => match ($command[12] ?? '') {
            'quire:about' => self::ok($command, $report),
            'quire:settings:set' => null === $settings ? self::ok($command, '') : new ProcessResult(self::strings($command), 1, '', $settings),
            'quire:settings:clear' => null === $clear ? self::ok($command, '') : new ProcessResult(self::strings($command), 1, '', $clear),
            default => self::ok($command, ''),
        };
    }

    /**
     * @return list<string> The site's console commands run so far, e.g. "quire:restore", in its running
     *                      containers or in one-off ones
     */
    private function consoles(): array
    {
        /** @var list<list<string>> $commands Run since the last reset (a property: written by respond()) */
        $commands = $this->commands;
        $consoles = array_filter($commands, static fn (array $command): bool => 'compose' === ($command[1] ?? null) && \in_array($command[8] ?? null, ['exec', 'run'], true));

        return array_values(array_map(static fn (array $command): string => self::asExec($command)[12] ?? '', $consoles));
    }

    /**
     * "docker compose … run --rm --no-deps -T [-e NAME=value …] <service> <command…>" as the same command
     * in the service's running container ("exec -T <service> <command…>"); any other command as it is.
     *
     * @param list<string> $command
     *
     * @return list<string>
     */
    private static function asExec(array $command): array
    {
        if ('run' !== ($command[8] ?? null)) {
            return $command;
        }

        $i = 9;

        while ($i < \count($command) && str_starts_with($command[$i], '-')) {
            $i += \in_array($command[$i], ['-e', '--name'], true) ? 2 : 1;
        }

        return [...\array_slice($command, 0, 8), 'exec', '-T', ...\array_slice($command, $i)];
    }

    /** A skeleton with the files a Quire site's folder has (a restore checks for them) */
    private function skeletonWithItsFiles(): void
    {
        $this->script['composer create-project'] = static function (array $command): ProcessResult {
            mkdir(self::argument($command, 3), 0o755, true);

            foreach (['compose.yaml' => "services: {}\n", 'compose.prod.yaml' => "services: {}\n", 'composer.json' => '{}'] as $file => $content) {
                file_put_contents(self::argument($command, 3).'/'.$file, $content);
            }

            return self::ok($command, "Installing quire/skeleton (v0.1.1)\n");
        };
    }

    /**
     * @return list<string> The names the override gives the site on its link, as Compose would merge them
     */
    private function aliases(): array
    {
        $override = $this->paths->site($this->name).'/compose.server.yaml';
        /** @var array{services?: array{php?: array{networks?: array<string, array{aliases?: list<string>}|null>}}} $written */
        $written = is_file($override) ? Yaml::parse((string) file_get_contents($override), Yaml::PARSE_CUSTOM_TAGS) : [];

        return $written['services']['php']['networks']['quire-link-'.$this->name->value]['aliases'] ?? ['jane.example.quire.internal', 'www.jane.example.quire.internal'];
    }

    private function request(): SiteRequest
    {
        return new SiteRequest($this->name, [new Domain('jane.example'), new Domain('www.jane.example')], 'Jane\'s notes', 'jane@example.com', false, '^0.1');
    }

    /**
     * @return array<string, mixed> The site's configuration as Compose would resolve it
     */
    private function config(): array
    {
        $directory = $this->paths->site($this->name);
        $build = ['context' => $directory, 'dockerfile' => 'Dockerfile'];
        $project = $this->name->value;
        $link = 'quire-link-'.$project;
        // Its addresses, as SiteLinks gave them
        $subnet = (string) (new SiteNetworks($this->connection, $this->schema)->find($this->name)->project ?? '10.72.0.32/27');
        $networks = ['default' => ['name' => $project.'_default', 'ipam' => ['config' => [['subnet' => $subnet]]]], $link => ['name' => $link, 'external' => true]];
        $php = ['image' => 'quire-sites/'.$project.'/php-prod', 'build' => $build, 'cap_drop' => ['ALL'], 'security_opt' => ['no-new-privileges=true'], 'mem_limit' => '536870912', 'pids_limit' => 256, 'networks' => ['default' => null, $link => ['aliases' => $this->aliases()]], 'volumes' => [['type' => 'volume', 'source' => 'storage_data', 'target' => '/app/storage']]];

        if ($this->ownDatabase) {
            return [
                'name' => $project,
                'networks' => $networks,
                'services' => [
                    'php' => $php,
                    'worker' => ['image' => 'quire-sites/'.$project.'/php-prod', 'build' => $build, 'cap_drop' => ['ALL'], 'security_opt' => ['no-new-privileges=true'], 'mem_limit' => '536870912', 'pids_limit' => 256, 'networks' => ['default' => null]],
                    'database' => ['image' => 'postgres:18-alpine', 'cap_drop' => ['ALL'], 'security_opt' => ['no-new-privileges=true'], 'mem_limit' => '536870912', 'pids_limit' => 256, 'networks' => ['default' => null], 'volumes' => [['type' => 'volume', 'source' => 'database_data', 'target' => '/var/lib/postgresql']]],
                ],
                'volumes' => ['storage_data' => ['name' => $project.'_storage_data'], 'database_data' => ['name' => $project.'_database_data']],
            ];
        }

        return [
            'name' => $project,
            'networks' => $networks,
            'services' => [
                'php' => $php,
                'worker' => ['image' => 'quire-sites/'.$project.'/php-prod', 'build' => $build, 'cap_drop' => ['ALL'], 'security_opt' => ['no-new-privileges=true'], 'mem_limit' => '536870912', 'pids_limit' => 256, 'networks' => ['default' => null, $link => null]],
            ],
            'volumes' => ['storage_data' => ['name' => $project.'_storage_data']],
        ];
    }

    /**
     * @param array<mixed> $command
     */
    private static function ok(array $command, string $output): ProcessResult
    {
        return new ProcessResult(self::strings($command), 0, $output, '');
    }

    /**
     * @param array<mixed> $command
     */
    private static function argument(array $command, int $index): string
    {
        return self::strings($command)[$index] ?? '';
    }

    /**
     * @param array<mixed> $command
     *
     * @return list<string>
     */
    private static function strings(array $command): array
    {
        return array_values(array_map(static fn (mixed $part): string => \is_scalar($part) ? (string) $part : '', $command));
    }

    private function envValue(string $env, string $name): string
    {
        return 1 === preg_match(\sprintf("/^%s='([^']*)'\$/m", $name), $env, $match) ? $match[1] : 'not there';
    }
}
