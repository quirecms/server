<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Server\Backup\SiteDatabaseDumps;
use Quire\Server\Database\DatabaseRestore;
use Quire\Server\Database\SiteDatabases;
use Quire\Server\Docker\Builders;
use Quire\Server\Docker\Compose;
use Quire\Server\Docker\ComposeFiles;
use Quire\Server\Docker\ComposePolicy;
use Quire\Server\Docker\Images;
use Quire\Server\Docker\RuntimeImages;
use Quire\Server\Docker\SkeletonInstaller;
use Quire\Server\FrontDoor\DomainDirectory;
use Quire\Server\Git\DeployKeys;
use Quire\Server\Git\Git;
use Quire\Server\Git\GitPoller;
use Quire\Server\Git\Repository;
use Quire\Server\Network\SiteNetworkRange;
use Quire\Server\Operation\OperationLog;
use Quire\Server\Operation\SiteManager;
use Quire\Server\Process\ProcessResult;
use Quire\Server\Registry\RuntimeBuilds;
use Quire\Server\Registry\RuntimeFloors;
use Quire\Server\Registry\SiteGit;
use Quire\Server\Registry\SiteLock;
use Quire\Server\Registry\SiteNetworks;
use Quire\Server\Registry\SiteRegistry;
use Quire\Server\Registry\SiteUpdates;
use Quire\Server\Site\Domain;
use Quire\Server\Site\ServerPaths;
use Quire\Server\Site\Site;
use Quire\Server\Site\SiteFiles;
use Quire\Server\Site\SiteName;
use Quire\Server\Tests\GateFixture;
use Quire\Server\Tests\Registry\RegistryTestCase;
use Quire\Server\Tests\ScriptedRunner;
use Quire\Server\Update\ReleaseCheck;
use Quire\Server\Update\SiteUpdater;
use Quire\Server\Update\SkeletonFiles;
use Quire\Server\Update\UpdateFailed;
use Quire\Server\Update\UpdatePlan;
use Quire\Server\Update\UpdatePlanner;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Updating a site and undoing it, with Docker scripted as it would behave (which image each name
 * points to, which one runs, how many migrations the running one's database has), and the real
 * registry and files: above all, what the site is left with when something fails.
 */
final class SiteUpdaterTest extends RegistryTestCase
{
    private const string OLD = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';
    private const string NEW = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';
    private const string COMMIT_1 = 'c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1';
    private const string COMMIT_2 = 'c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2';

    private string $root;
    private SiteName $name;
    private ServerPaths $paths;
    private SiteRegistry $registry;
    private SiteUpdates $updates;
    private OperationLog $operations;
    private ScriptedRunner $runner;
    private SiteGit $repositories;
    private DeployKeys $keys;
    private Git $git;

    /** Git mode: the commit the site's folder has, and the branch's newest in the repository */
    private string $checkedOut = self::COMMIT_1;
    private string $remote = self::COMMIT_2;

    /** @var array<string, string> Image name => ID */
    private array $tags = ['quire-sites/jane/php-prod' => self::OLD];

    /** The image the site's containers run */
    private string $running = self::OLD;

    /** Whether a release's intent was there while it built */
    private bool $intentAtBuild = false;

    /** What the release's intent says while it starts the new version ('' to read it) */
    private ?string $intentDuringUp = null;

    /** @var array<string, int> Migrations the database has run, by the image that ran them */
    private array $migrations = [self::OLD => 19, self::NEW => 19];
    private int $executed = 19;

    /** @var array<string, int> The site's own migrations its database has run, by the image that ran them */
    private array $siteMigrations = [self::OLD => 3, self::NEW => 3];
    private int $siteExecuted = 3;

    /** @var array<string, string> What quire:about prints once its contract was read, by the image */
    private array $aboutAfterContract = [];

    /** @var array<string, int> How many times quire:about ran, by the image */
    private array $aboutRuns = [];

    /** @var array<string, array{int, int}> Migrations left pending once an image started (Quire's, the site's own), by the image */
    private array $pending = [];

    /** @var array<string, string> The Quire each image runs, as quire:about reports it (none: not reported) */
    private array $quireVersions = [];

    /** @var list<string> Images whose Quire doesn't report the site's own migrations (before 0.6) */
    private array $withoutSiteMigrations = [];
    private bool $buildFails = false;

    /** quire:backup's exit code: 3 when some stored files aren't in its backup */
    private int $backupExit = 0;

    /** @var list<string> Images that answer the smoke check */
    private array $healthy = [self::OLD, self::NEW];

    /** @var array<string, int> The server contract each image's code keeps, by its image (1 otherwise) */
    private array $contracts = [];

    /** How many "up" may still succeed (null: all) */
    private ?int $ups = null;

    /** @var list<string> Backups restored */
    private array $restored = [];

    /** @var list<string> The services stopped until the next "up" */
    private array $stopped = [];

    /** @var list<string>|null The services stopped while it was backed up */
    private ?array $stoppedAtBackup = null;

    /** @var list<list<string>> The services each "up" named (none: all) */
    private array $upServices = [];

    /** @var list<string>|null The services stopped while a backup was restored */
    private ?array $stoppedAtRestore = null;

    /** @var list<list<string>> The services stopped as each one-off container ran */
    private array $oneOffs = [];

    /** Whether quire:restore fails (as for a backup of another version of Quire) */
    private bool $restoreFails = false;

    private const string THEME = "{\n  \"require\": {\"quire/core\": \"^0.1\"}\n}";

    /** Whether the site has a worker service */
    private bool $withWorker = true;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/quire-updater-'.bin2hex(random_bytes(6));
        $this->paths = new ServerPaths($this->root);
        $this->name = new SiteName('jane');
        $this->registry = new SiteRegistry($this->connection, $this->schema);
        $this->updates = new SiteUpdates($this->connection, $this->schema);
        $this->operations = new OperationLog($this->connection, $this->schema);
        $this->registry->add($this->name, [new Domain('jane.example')], Site::SHARED_DATABASE, 'jane');
        // Its addresses, as adding it gave them
        new SiteNetworks($this->connection, $this->schema)->allocate($this->name, new SiteNetworkRange(SiteNetworkRange::DEFAULT), []);
        $this->registry->setStatus($this->name, Site::RUNNING);

        $site = $this->paths->site($this->name);
        $filesystem = new Filesystem();
        $filesystem->dumpFile($site.'/composer.json', '{"require": {"quire/core": "^0.1"}}');
        $filesystem->dumpFile($site.'/composer.lock', LockTest::lock(['quire/core' => 'v0.1.0'])->content);
        $filesystem->dumpFile($site.'/Dockerfile', 'FROM 0.1.0');
        $filesystem->dumpFile($site.'/'.SiteFiles::ENV_FILE, "COMPOSE_PROJECT_NAME='jane'\nQUIRE_DATABASE_PASSWORD='the-site-password'\n");

        $this->runner = new ScriptedRunner([
            ...GateFixture::networkScript(),
            'docker compose config' => fn (array $command): ProcessResult => ScriptedRunner::ok($command, json_encode($this->config(), \JSON_THROW_ON_ERROR)),
            'docker buildx inspect' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'docker buildx prune' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'docker container stop' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'docker container ls' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'docker container rm' => static fn (array $command): ProcessResult => ScriptedRunner::failed($command, "Error response from daemon: No such container\n"),
            'docker compose build' => function (array $command): ProcessResult {
                $this->intentAtBuild = is_file($this->intentFile());

                if ($this->buildFails) {
                    // As a build can: the image's name moved to what it got done before it failed
                    $this->tags['quire-sites/jane/php-prod'] = 'sha256:5555555555555555555555555555555555555555555555555555555555555555';

                    return ScriptedRunner::failed($command, "composer install: your requirements could not be resolved\n");
                }

                $this->tags['quire-sites/jane/php-prod'] = self::NEW;

                return ScriptedRunner::ok($command);
            },
            // A site's container (the image it runs), or its builder (Builders: the BuildKit it was made with)
            'docker container inspect' => fn (array $command): ProcessResult => ScriptedRunner::ok($command, (str_starts_with($command[5], 'quire-buildkit-') ? Builders::BUILDKIT.' true' : $this->running)."\n"),
            'docker compose stop' => function (array $command): ProcessResult {
                $this->stopped = \array_slice($command, 9);

                return ScriptedRunner::ok($command);
            },
            'docker compose up' => function (array $command): ProcessResult {
                // The services named after its options: all of them when none is
                $services = \array_slice($command, (int) array_search('--no-build', $command, true) + 1);
                $named = array_values(array_filter($services, static fn (string $part): bool => !str_starts_with($part, '--')));
                $this->upServices[] = $named;
                // It starts what it names, all of it when it names none.
                $this->stopped = [] === $named ? [] : array_values(array_diff($this->stopped, $named));

                if (null !== $this->intentDuringUp && is_file($this->intentFile())) {
                    $this->intentDuringUp = (string) file_get_contents($this->intentFile());
                }

                if (null !== $this->ups && $this->ups-- <= 0) {
                    return ScriptedRunner::failed($command, "container jane-php-1 is unhealthy\n");
                }

                $this->running = $this->tags['quire-sites/jane/php-prod'];
                // Migrations run as it starts.
                $this->executed = max($this->executed, $this->migrations[$this->running]);
                $this->siteExecuted = max($this->siteExecuted, $this->siteMigrations[$this->running]);

                return ScriptedRunner::ok($command);
            },
            // A one-off container of a service (a restore's): removed after, none of its network aliases, nothing else started
            'docker compose run' => function (array $command, ?string $directory, ?string $inputFile): ProcessResult {
                // Named as the gate allows its alias on the site's link (Gate::scope)
                self::assertSame(['--rm', '--no-deps', '-T', '--name', 'jane-php-oneoff', '-e', 'QUIRE_SKIP_MIGRATIONS=1', 'php', 'bin/console', 'quire:restore'], \array_slice($command, 9, 10));
                self::assertSame(['docker', 'container', 'rm', '--force', 'jane-php-oneoff'], $this->runner->runs[\count($this->runner->runs) - 2]['command'] ?? null, 'One a run cut short left is removed first.');
                self::assertNotContains('--use-aliases', $command);
                $this->oneOffs[] = $this->stopped;

                return $this->restore($command, $inputFile);
            },
            'docker compose exec' => fn (array $command, ?string $directory, ?string $inputFile): ProcessResult => \in_array($command[11] ?? '', $this->stopped, true) ? ScriptedRunner::failed($command, \sprintf("service \"%s\" is not running\n", $command[11])) : match ($command[11] ?? '') {
                'php' => \in_array($this->running, $this->healthy, true) ? ScriptedRunner::ok($command) : ScriptedRunner::failed($command, "/_quire/health: 500\n"),
                'bin/console' => match ($command[12] ?? '') {
                    'quire:about' => ScriptedRunner::ok($command, $this->afterContract() ?? (string) json_encode($this->quireReport() + ['contract' => $this->contracts[$this->running] ?? 1, 'migrations' => ['executed' => $this->executed, 'pending' => $this->pending[$this->running][0] ?? 0] + (\in_array($this->running, $this->withoutSiteMigrations, true) ? [] : ['site' => ['executed' => $this->siteExecuted, 'pending' => $this->pending[$this->running][1] ?? 0]])])),
                    'quire:restore' => $this->restore($command, $inputFile),
                    'quire:backup' => new ProcessResult($command, $this->backupExit, 0 === $this->backupExit ? '' : " [WARNING] 1 stored file(s) were missing, so the backup has no good copy of them:\n           media:ab/cd.jpg\n", ''),
                    default => ScriptedRunner::ok($command),
                },
                // The backup's manifest (server contract 2)
                'tar' => ScriptedRunner::ok($command, (string) json_encode(0 === $this->backupExit ? ['complete' => true, 'absent' => []] : ['complete' => false, 'absent' => [['file' => 'media:ab/cd.jpg', 'reason' => 'missing']]])),
                default => ScriptedRunner::ok($command),
            },
            'docker compose cp' => function (array $command): ProcessResult {
                // Out of the site: its backup. (Nothing is copied into it.) Its web container makes it.
                self::assertNotContains('php', $this->stopped);
                $this->stoppedAtBackup = $this->stopped;
                self::assertStringStartsWith('php:', $command[10]);
                file_put_contents($command[11], 'backup');

                return ScriptedRunner::ok($command);
            },
            'docker image inspect' => fn (array $command): ProcessResult => isset($this->tags[$command[5]]) ? ScriptedRunner::ok($command, $this->tags[$command[5]]."\n") : ScriptedRunner::failed($command, 'No such image'),
            'docker image tag' => function (array $command): ProcessResult {
                $this->tags[$command[4]] = $command[3];

                return ScriptedRunner::ok($command);
            },
            // The server's PostgreSQL, where a site's database is dumped and restored (SiteDatabaseDumps)
            'docker ps --quiet' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command, "abcdef123456\n"),
            'docker exec -e' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'docker cp --quiet' => static function (array $command): ProcessResult {
                file_put_contents($command[4], 'the site\'s own tables');

                return ScriptedRunner::ok($command);
            },
            'docker exec abcdef123456' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'docker exec --interactive' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'git ls-remote' => fn (array $command): ProcessResult => ScriptedRunner::ok($command, $this->remote."\trefs/heads/main\n"),
            'git fetch' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'git rev-parse' => fn (array $command): ProcessResult => ScriptedRunner::ok($command, (str_starts_with((string) end($command), 'HEAD') ? $this->checkedOut : $this->remote)."\n"),
            'git merge-base' => static fn (array $command): ProcessResult => \in_array($command[\count($command) - 2], [self::COMMIT_1, self::COMMIT_2], true) ? ScriptedRunner::ok($command) : ScriptedRunner::failed($command, ''),
            'git reset' => function (array $command): ProcessResult {
                $this->checkedOut = (string) end($command);
                // The commit's files: its Dockerfile names it.
                file_put_contents($this->paths->site($this->name).'/Dockerfile', 'FROM '.$this->checkedOut);

                return ScriptedRunner::ok($command);
            },
            'git clean' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'git ls-tree' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'git status' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
        ]);
        $this->keys = new DeployKeys($this->runner, $this->paths);
        $this->git = new Git($this->runner, $this->keys, new \Quire\Server\Git\GitHosts(resolve: static fn (): array => ['140.82.121.4']));
        $this->repositories = new SiteGit($this->connection, $this->schema);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
        parent::tearDown();
    }

    public function testUpdatingASite(): void
    {
        $said = [];
        $this->updater()->update($this->plan(), false, 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        });

        self::assertSame(['Keeping its files as they are, to put them back', 'Changing its files', 'Checking and building the new version (a few minutes; it keeps running meanwhile)', 'Pausing its background jobs', 'Backing it up', 'Starting the new version (a few seconds offline)', 'Checking it'], $said);
        self::assertSame(self::NEW, $this->running);
        self::assertSame(self::OLD, $this->tags['quire-sites/jane/php-prod:before-update'], 'The image it ran keeps a name: nothing prunes it while the update can be undone.');
        $site = $this->paths->site($this->name);
        self::assertStringContainsString('v0.1.1', (string) file_get_contents($site.'/composer.lock'));
        self::assertSame('FROM 0.1.1', file_get_contents($site.'/Dockerfile'));
        self::assertSame('{"require": {"quire/core": "^0.1.1"}}', file_get_contents($site.'/composer.json'), 'Its composer.json goes with its lock.');

        // Built while the old version runs; its jobs paused, then backed up just before it's stopped; checked after.
        $order = array_values(array_filter($this->runner->keys(), static fn (string $key): bool => \in_array($key, ['docker compose build', 'docker compose stop', 'docker compose up', 'docker compose cp'], true)));
        self::assertSame(['docker compose build', 'docker compose stop', 'docker compose cp', 'docker compose up'], $order);
        self::assertSame([], $this->stopped, 'Its jobs run again with the new version.');

        $update = $this->updates->undoable($this->name);
        self::assertNotNull($update);
        self::assertSame([self::OLD, self::NEW, false, 'v0.1.0', 'v0.1.1'], [$update['image_before'], $update['image_after'], $update['migrations_ran'], $update['quire_from'], $update['quire_to']]);
        self::assertSame(['site.update', 'succeeded'], [$this->operations->latest()[0]['action'], $this->operations->latest()[0]['status']]);
    }

    public function testItsJobsArePausedBeforeItsBackupSoNoneRunsTheOldVersionOnTheNewDatabase(): void
    {
        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        self::assertSame(['worker'], $this->stoppedAtBackup, 'Only its worker: the site still answers while it\'s backed up.');
        self::assertSame([], $this->stopped);
    }

    public function testASiteWithoutAWorkerHasNoJobsToPause(): void
    {
        $this->withWorker = false;

        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        self::assertNotContains('docker compose stop', $this->runner->keys());
        self::assertSame(self::NEW, $this->running);
    }

    public function testJobsPausedForABackupThatFailsRunAgain(): void
    {
        $this->backupExit = 1;

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('A backup that failed stops the update.');
        } catch (UpdateFailed) {
        }

        self::assertContains('docker compose stop', $this->runner->keys());
        self::assertSame([], $this->stopped, 'Rolling back starts them again.');
        self::assertSame(self::OLD, $this->running);
    }

    public function testRebuildingASiteOnANewerRuntime(): void
    {
        $site = $this->paths->site($this->name);
        $before = [(string) file_get_contents($site.'/composer.lock'), (string) file_get_contents($site.'/Dockerfile')];

        $this->updater()->rebuild($this->name, 'Quire\'s runtime has a newer build', 'agent', 'automatic', static fn (): null => null);

        self::assertSame(self::NEW, $this->running, 'Built again, and started.');
        self::assertSame($before, [(string) file_get_contents($site.'/composer.lock'), (string) file_get_contents($site.'/Dockerfile')], 'Its code as it was.');
        self::assertSame(['docker compose build', 'docker compose cp', 'docker compose up'], array_values(array_filter($this->runner->keys(), static fn (string $key): bool => \in_array($key, ['docker compose build', 'docker compose up', 'docker compose cp'], true))), 'Built beside, backed up, then started.');
        self::assertSame(['site.rebuild', 'succeeded', 'automatic'], [$this->operations->latest()[0]['action'], $this->operations->latest()[0]['status'], $this->operations->latest()[0]['requested_by']]);
        self::assertNull($this->updates->undoable($this->name), 'Not an update to undo.');
    }

    public function testARebuildThatDoesntAnswerIsRolledBack(): void
    {
        $this->healthy = [self::OLD];

        try {
            $this->updater()->rebuild($this->name, 'Quire\'s runtime has a newer build', 'agent', 'automatic', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored);
        }

        self::assertSame(self::OLD, $this->running, 'The image it had runs again.');
        self::assertSame([], $this->restored, 'No migration ran: its database is kept.');
        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
    }

    public function testItsOwnThemesFileChangesWithItAndGoesBackWithAnUndo(): void
    {
        $theme = $this->ownTheme();
        $updater = $this->updater();
        $updater->update($this->planWithOwnTheme(), false, 'cli', 'darko', static fn (): null => null);
        self::assertSame('{"require": {"quire/core": "^0.1.1"}}', file_get_contents($theme));
        self::assertStringContainsString('themes/jane/composer.json: quire/core ^0.1 → ^0.1.1', implode("\n", $this->operations->lines($this->operations->latest()[0]['id'])));

        $updater->undo($this->name, false, 'cli', 'darko', static fn (): null => null);
        self::assertSame(self::THEME, file_get_contents($theme));
    }

    public function testItsOwnThemesFileIsAsItWasAfterAnUpdateThatFails(): void
    {
        $theme = $this->ownTheme();
        $this->healthy = [self::OLD];

        try {
            $this->updater()->update($this->planWithOwnTheme(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored);
        }

        self::assertContains('docker compose up', $this->runner->keys(), 'After the swap.');
        self::assertSame(self::THEME, file_get_contents($theme), 'Byte for byte.');
    }

    public function testWhatACrashPutsBackHasItsOwnThemesFile(): void
    {
        $theme = $this->ownTheme();
        $build = $this->runner->script['docker compose build'];
        $intent = null;
        $script = function (array $command, ?string $directory, ?string $inputFile) use ($build, &$intent): ProcessResult {
            $intent = (string) file_get_contents($this->intentFile());

            return $build(array_values(array_filter($command, \is_string(...))), $directory, $inputFile);
        };
        $this->runner->script['docker compose build'] = $script;
        $updater = $this->updater();
        $updater->update($this->planWithOwnTheme(), false, 'cli', 'darko', static fn (): null => null);
        self::assertNotNull($intent);

        // As if the agent had stopped while it built
        file_put_contents($this->intentFile(), $intent);
        self::assertSame(['jane' => 'put back as it was before'], $updater->recoverInterrupted(static fn (): null => null));
        self::assertSame(self::THEME, file_get_contents($theme));
    }

    public function testAThemeEditedSinceThePlanStopsIt(): void
    {
        $theme = $this->ownTheme();
        $plan = $this->planWithOwnTheme();
        file_put_contents($theme, '{"require": {"quire/core": "^0.1", "acme/new": "^1.0"}}');

        $this->expectExceptionMessageIsOrContains('changed since the update was planned');
        $this->updater()->update($plan, false, 'cli', 'darko', static fn (): null => null);
    }

    public function testAFailedBuildChangesNothing(): void
    {
        $this->buildFails = true;
        $site = $this->paths->site($this->name);
        $before = [(string) file_get_contents($site.'/composer.lock'), (string) file_get_contents($site.'/Dockerfile')];

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored);
            self::assertStringContainsString('could not be resolved', $e->getMessage());
        }

        self::assertSame($before, [(string) file_get_contents($site.'/composer.lock'), (string) file_get_contents($site.'/Dockerfile')], 'Its files as they were.');
        self::assertSame(self::OLD, $this->tags['quire-sites/jane/php-prod'], 'Its image\'s name back on the image it runs: its next start isn\'t what the failed build left.');
        self::assertSame('{"require": {"quire/core": "^0.1"}}', file_get_contents($site.'/composer.json'));
        self::assertNotContains('docker compose up', $this->runner->keys(), 'Never stopped.');
        self::assertNotContains('docker compose cp', $this->runner->keys());
        self::assertNull($this->updates->undoable($this->name));
        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
    }

    public function testAVersionThatDoesntAnswerIsRolledBackWithItsBackupWhenItsMigrationsRan(): void
    {
        $this->healthy = [self::OLD];
        $this->migrations[self::NEW] = 21;

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored, 'Rolled back.');
        }

        self::assertSame(self::OLD, $this->running, 'The image it had runs again.');
        $ups = array_keys(array_filter($this->runner->keys(), static fn (string $key): bool => 'docker compose up' === $key));
        $checks = array_keys(array_filter($this->runner->runs, static fn (array $run): bool => \in_array('-r', $run['command'], true)));
        self::assertGreaterThan(end($ups), end($checks), 'And it\'s checked once rolled back.');
        self::assertCount(1, $this->restored, 'Its database as before the update: the new migrations ran.');
        self::assertStringContainsString('/backups/jane/update-', $this->restored[0]);
        self::assertSame('FROM 0.1.0', file_get_contents($this->paths->site($this->name).'/Dockerfile'));
        self::assertStringContainsString('v0.1.0', (string) file_get_contents($this->paths->site($this->name).'/composer.lock'));
        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
        $operation = $this->operations->latest()[0];
        self::assertSame('failed', $operation['status']);
        self::assertStringStartsWith('The update failed and was rolled back', (string) $operation['error']);
    }

    public function testAVersionThatKeepsANewerServerContractIsRolledBack(): void
    {
        // Code the feed doesn't list: only once it runs does it say which contract it keeps.
        $this->contracts[self::NEW] = ReleaseCheck::CONTRACT + 1;
        $this->migrations[self::NEW] = 21;

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored, 'Rolled back.');
            self::assertStringContainsString(\sprintf('keeps server contract %d; this server knows up to %d', ReleaseCheck::CONTRACT + 1, ReleaseCheck::CONTRACT), $e->getMessage());
        }

        self::assertSame(self::OLD, $this->running, 'The image it had runs again.');
        self::assertCount(1, $this->restored, 'Its database as before: the new version\'s migrations ran.');
        self::assertSame('FROM 0.1.0', file_get_contents($this->paths->site($this->name).'/Dockerfile'));
        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
    }

    public function testWithoutNewMigrationsTheRollBackKeepsTheDatabase(): void
    {
        $this->healthy = [self::OLD];

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed) {
        }

        self::assertSame(self::OLD, $this->running);
        self::assertSame([], $this->restored, 'Nothing changed in its database: nothing lost to a restore.');
    }

    public function testAVersionThatRanOnlyTheSitesOwnMigrationsIsRolledBackWithItsBackup(): void
    {
        $this->healthy = [self::OLD];
        $this->siteMigrations[self::NEW] = 4;

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored, 'Rolled back.');
        }

        self::assertSame(self::OLD, $this->running);
        self::assertCount(1, $this->restored, 'Its database as before the update: its own new migration ran.');
        self::assertSame(3, $this->siteExecuted);
    }

    public function testAVersionThatLeftAnExtensionsMigrationPendingIsRolledBackWithItsBackup(): void
    {
        // As a build made without the enabled extensions does: core's migration ran, an extension's didn't
        $this->migrations[self::NEW] = 20;
        $this->pending[self::NEW] = [1, 0];

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored, 'Rolled back.');
            self::assertStringContainsString('1 of Quire and its extensions, 0 of the site\'s own are pending', $e->getMessage());
            self::assertStringContainsString('Take the site to Quire 0.6.1 or later', $e->getMessage(), 'What fixes it: Quire 0.6.0 and earlier skip extensions\' new migrations as their image starts.');
        }

        self::assertSame(self::OLD, $this->running);
        self::assertCount(1, $this->restored, 'Its database as before the update: some of its migrations ran.');
        self::assertNull($this->updates->undoable($this->name));
    }

    public function testAnUpdateToAQuireThatRunsThemIsntToldToGoThere(): void
    {
        // Quire 0.6.1 and later run their extensions' migrations as they start: something else left one
        $this->migrations[self::NEW] = 20;
        $this->pending[self::NEW] = [1, 0];
        $this->quireVersions[self::NEW] = 'v0.6.1';

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored, 'Rolled back all the same.');
            self::assertStringContainsString('1 of Quire and its extensions, 0 of the site\'s own are pending', $e->getMessage());
            self::assertStringNotContainsString('Quire 0.6.1', $e->getMessage(), 'It goes there already.');
        }
    }

    public function testAVersionThatLeftTheSitesOwnMigrationPendingIsRolledBack(): void
    {
        $this->pending[self::NEW] = [0, 2];

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored, 'Rolled back.');
            self::assertStringContainsString('0 of Quire and its extensions, 2 of the site\'s own are pending', $e->getMessage());
            self::assertStringNotContainsString('Quire 0.6.1', $e->getMessage(), 'The site\'s own: no Quire version runs them.');
        }

        self::assertSame(self::OLD, $this->running);
        self::assertSame([], $this->restored, 'No migration ran: no backup to restore.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reportsWithoutPendingMigrations(): iterable
    {
        yield 'not JSON' => ['PHP Fatal error: out of memory'];
        // As quire:about reports it when its database part fails
        yield 'no migrations' => ['{"contract": 2, "migrations": null}'];
        yield 'migrations without pending' => ['{"contract": 2, "migrations": {"executed": 19}}'];
        yield 'pending not a number' => ['{"contract": 2, "migrations": {"executed": 19, "pending": "1"}}'];
    }

    #[DataProvider('reportsWithoutPendingMigrations')]
    public function testAVersionKeepingContract2WhosePendingMigrationsCantBeReadIsRolledBack(string $report): void
    {
        $this->contracts[self::NEW] = 2;
        // Its contract is read first; then the report fails
        $this->aboutAfterContract[self::NEW] = $report;

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored, 'Rolled back.');
        }

        self::assertSame(self::OLD, $this->running);
        self::assertCount(1, $this->restored, 'Whether its migrations ran isn\'t known: its backup is restored.');
    }

    public function testAVersionKeepingContract2WithoutTheSitesOwnMigrationsIsCheckedOnQuiresOnly(): void
    {
        $this->contracts[self::NEW] = 2;
        $this->withoutSiteMigrations = [self::NEW];

        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        self::assertSame(self::NEW, $this->running);
    }

    public function testAVersionBeforeContract2WhoseReportHasNoMigrationsIsKept(): void
    {
        $this->aboutAfterContract[self::NEW] = '{"contract": 1}';

        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        self::assertSame(self::NEW, $this->running);
    }

    public function testAVersionWhoseQuireDoesntReportTheSitesOwnPendingMigrationsIsCheckedOnQuiresOnly(): void
    {
        $this->withoutSiteMigrations = [self::NEW];

        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        self::assertSame(self::NEW, $this->running);
    }

    public function testAVersionWhoseQuireDoesntReportTheSitesOwnMigrationsIsRolledBackWithItsBackup(): void
    {
        // Its migrations may have run: the count of the site's own isn't known.
        $this->healthy = [self::OLD];
        $this->withoutSiteMigrations = [self::OLD, self::NEW];

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored, 'Rolled back.');
        }

        self::assertSame(self::OLD, $this->running);
        self::assertCount(1, $this->restored, 'Its database as before the update: the site\'s own migrations may have run.');
    }

    public function testAnUpdateFromAQuireThatDoesntReportTheSitesOwnMigrationsMayHaveChangedTheDatabase(): void
    {
        $this->withoutSiteMigrations = [self::OLD];

        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        $update = $this->updates->undoable($this->name);
        self::assertNotNull($update);
        self::assertNull($update['migrations_ran'], 'Not known: undoing it restores its backup.');
    }

    public function testAnUpdateThatRanOnlyTheSitesOwnMigrationsChangedTheDatabase(): void
    {
        $this->siteMigrations[self::NEW] = 4;

        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        self::assertTrue($this->updates->undoable($this->name)['migrations_ran'] ?? null, 'Undoing it restores its backup.');
    }

    public function testWhenRollingBackFailsTooTheSiteIsMarkedFailed(): void
    {
        $this->healthy = [];
        $this->ups = 1;

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertFalse($e->restored);
        }

        self::assertSame(Site::FAILED, $this->registry->get($this->name)?->status);
        self::assertStringContainsString('Its backup: '.$this->paths->backups($this->name).'/update-', (string) $this->operations->latest()[0]['error'], 'Where its backup is, for a person.');
    }

    public function testWhileItRunsAReleaseSaysHowToPutItsSiteBack(): void
    {
        $this->intentDuringUp = '';
        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        self::assertNotSame('', $this->intentDuringUp, 'Written before the swap.');
        /** @var array{image_before: string, backup: string, put_back: array{paths: list<string>}} $intent */
        $intent = json_decode($this->intentDuringUp, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(self::OLD, $intent['image_before']);
        self::assertStringContainsString('/backups/jane/update-', $intent['backup']);
        self::assertSame(['composer.json', 'composer.lock'], \array_slice($intent['put_back']['paths'], 0, 2));
        self::assertFileDoesNotExist($this->intentFile(), 'Over: gone.');
    }

    public function testItsIntentIsThereWhileItBuilds(): void
    {
        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        self::assertTrue($this->intentAtBuild, 'A crash while it builds leaves its files put back too.');
    }

    public function testAFailedBuildLeavesNoIntent(): void
    {
        $this->buildFails = true;

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
        } catch (UpdateFailed) {
        }

        self::assertFileDoesNotExist($this->intentFile(), 'Put back already: nothing for the agent\'s start.');
    }

    public function testWithNoSavedCopyItsFilesAreLeftAsTheyAre(): void
    {
        // Cut short before its files were saved: they hadn't changed
        $site = $this->paths->site($this->name);
        new Filesystem()->dumpFile($this->intentFile(), (string) json_encode(['operation' => 'o', 'what' => 'update', 'image' => 'quire-sites/jane/php-prod', 'image_before' => self::OLD, 'backup' => null, 'put_back' => ['files' => $this->paths->backups($this->name).'/update-never/files', 'paths' => ['composer.json', 'composer.lock']]]));

        $this->updater()->recoverInterrupted(static fn (): null => null);

        self::assertFileExists($site.'/composer.json');
        self::assertFileExists($site.'/composer.lock');
    }

    public function testItGoesBackToTheImageItRanNotToWhatItsTagNames(): void
    {
        // A power cut after a build: the tag names that build (never run, maybe broken), the site the old one
        $this->tags['quire-sites/jane/php-prod'] = 'sha256:9999999999999999999999999999999999999999999999999999999999999999';
        // The new version doesn't answer: it's rolled back
        $this->healthy = [self::OLD];

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It wasn\'t rolled back.');
        } catch (UpdateFailed) {
        }

        self::assertSame(self::OLD, $this->running, 'Back on the image it ran.');
    }

    public function testAReleaseACrashCutShortIsPutBackAtTheAgentsStart(): void
    {
        // As a power cut leaves it: the new version runs, its files changed, its intent there
        $saved = $this->paths->backups($this->name).'/update-x/files';
        $site = $this->paths->site($this->name);
        new Filesystem()->dumpFile($saved.'/composer.lock', 'the old lock');
        new Filesystem()->dumpFile($saved.'/composer.json', 'the old json');
        file_put_contents($site.'/composer.lock', 'the new lock');
        $this->tags['quire-sites/jane/php-prod'] = self::NEW;
        $this->running = self::NEW;
        $backup = $this->paths->backups($this->name).'/update-x.tar';
        file_put_contents($backup, 'backup');
        file_put_contents($this->intentFile(), (string) json_encode(['operation' => 'o', 'what' => 'update', 'image' => 'quire-sites/jane/php-prod', 'image_before' => self::OLD, 'backup' => $backup, 'put_back' => ['files' => $saved, 'paths' => ['composer.json', 'composer.lock']]]));

        $outcomes = $this->updater()->recoverInterrupted(static fn (): null => null);

        self::assertSame(['jane' => 'put back as it was before'], $outcomes);
        self::assertSame(self::OLD, $this->running);
        self::assertSame('the old lock', file_get_contents($site.'/composer.lock'));
        self::assertSame([$backup], $this->restored, 'Its backup: the new version\'s migrations may have run.');
        self::assertFileDoesNotExist($this->intentFile());
        self::assertSame('site.recover', $this->operations->latest()[0]['action']);
        self::assertSame([], $this->updater()->recoverInterrupted(static fn (): null => null), 'Nothing twice.');
    }

    public function testASiteThatCantBePutBackIsMarkedFailed(): void
    {
        new Filesystem()->dumpFile($this->intentFile(), (string) json_encode(['operation' => 'o', 'what' => 'rebuild', 'image' => 'quire-sites/jane/php-prod', 'image_before' => self::OLD, 'backup' => null, 'put_back' => []]));
        $this->healthy = [];

        $outcomes = $this->updater()->recoverInterrupted(static fn (): null => null);

        self::assertNotSame('put back as it was before', $outcomes['jane'] ?? 'put back as it was before');
        self::assertSame(Site::FAILED, $this->registry->get($this->name)?->status);
        self::assertFileExists($this->intentFile(), 'Kept, for whoever puts it back by hand.');
    }

    public function testARollBackRestoresItsBackupWithNothingOfItRunning(): void
    {
        // The new version's migrations ran, then it didn't answer
        $this->healthy = [self::OLD];
        $this->migrations[self::NEW] = 21;

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored);
        }

        self::assertSame([['worker', 'php']], $this->oneOffs, 'Restored in a container of its own, the site\'s stopped: the old version never ran on the new version\'s database.');
        $keys = $this->runner->keys();
        $run = (int) array_search('docker compose run', $keys, true);
        $stop = (int) array_key_last(array_filter(\array_slice($keys, 0, $run, true), static fn (string $key): bool => 'docker compose stop' === $key));
        self::assertSame([], array_values(array_filter(\array_slice($keys, $stop, $run - $stop), static fn (string $key): bool => \in_array($key, ['docker compose up', 'docker compose exec'], true))), 'Nothing started between the stop and the restore.');
        // Then the rest of its database, then it starts and is checked
        $database = (int) array_search('docker exec --interactive', $keys, true);
        self::assertGreaterThan($run, $database);
        self::assertSame('docker compose up', array_first(array_filter(\array_slice($keys, $database + 1), static fn (string $key): bool => 'docker compose config' !== $key && 'docker container ls' !== $key && 'docker container inspect' !== $key && 'docker network inspect' !== $key)) ?? null);
        self::assertSame(self::OLD, $this->running);
        self::assertSame([], $this->stopped, 'All of it runs again.');
        self::assertFileDoesNotExist($this->restoreRecord(), 'Over.');
    }

    public function testARollBackWithoutMigrationsStartsTheOldVersionAtOnce(): void
    {
        $this->healthy = [self::OLD];

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
        } catch (UpdateFailed) {
        }

        self::assertSame([], $this->oneOffs, 'Nothing to restore.');
        $stops = array_values(array_filter($this->runner->runs, static fn (array $run): bool => 'docker compose stop' === ScriptedRunner::key($run['command'])));
        self::assertSame(['worker'], \array_slice(array_last($stops)['command'] ?? [], 9), 'Only its jobs were paused.');
        self::assertSame(self::OLD, $this->running);
    }

    public function testAReleasePutBackAtTheAgentsStartRestoresWithNothingOfItRunning(): void
    {
        $saved = $this->paths->backups($this->name).'/update-x/files';
        new Filesystem()->dumpFile($saved.'/composer.lock', 'the old lock');
        new Filesystem()->dumpFile($saved.'/composer.json', 'the old json');
        $this->tags['quire-sites/jane/php-prod'] = self::NEW;
        $this->running = self::NEW;
        $backup = $this->paths->backups($this->name).'/update-x.tar';
        file_put_contents($backup, 'backup');
        file_put_contents($this->intentFile(), (string) json_encode(['operation' => 'o', 'what' => 'update', 'image' => 'quire-sites/jane/php-prod', 'image_before' => self::OLD, 'backup' => $backup, 'put_back' => ['files' => $saved, 'paths' => ['composer.json', 'composer.lock']]]));

        $this->updater()->recoverInterrupted(static fn (): null => null);

        self::assertSame([['worker', 'php']], $this->oneOffs);
        self::assertCount(1, array_filter($this->runner->keys(), static fn (string $key): bool => 'docker compose up' === $key), 'Started once, after its restore.');
        self::assertGreaterThan(array_search('docker compose run', $this->runner->keys(), true), array_search('docker compose up', $this->runner->keys(), true));
        self::assertSame(self::OLD, $this->running);
    }

    public function testRestoringABackupPausesItsJobsForItsBackupAndRestoresWithNothingOfItRunning(): void
    {
        $backup = $this->paths->backups($this->name).'/offsite.tar';
        new Filesystem()->dumpFile($backup, 'backup');

        $current = $this->updater()->restoreBackup($this->name, $backup, [], 'cli', 'darko', static fn (): null => null);

        self::assertSame(['worker'], $this->stoppedAtBackup, 'No job wrote after the backup of it as it was.');
        self::assertSame([['worker', 'php']], $this->oneOffs);
        self::assertSame([$backup], $this->restored);
        self::assertStringContainsString('before-restore', $current);
        self::assertSame([], $this->stopped, 'All of it runs again.');
        self::assertFileDoesNotExist($this->restoreRecord());
    }

    public function testARestoreThatFailsPutsTheSiteBackTheSameWay(): void
    {
        $backup = $this->paths->backups($this->name).'/offsite.tar';
        new Filesystem()->dumpFile($backup, 'backup');
        $this->restoreFails = true;

        try {
            $this->updater()->restoreBackup($this->name, $backup, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored);
            self::assertStringContainsString('another version of Quire', $e->getMessage());
        }

        self::assertSame([['worker', 'php'], ['worker', 'php']], $this->oneOffs, 'Its backup from before, restored offline too.');
        self::assertCount(1, $this->restored);
        self::assertStringContainsString('before-restore', $this->restored[0]);
        self::assertSame([], $this->stopped);
        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
        self::assertFileDoesNotExist($this->restoreRecord());
    }

    public function testARestoreThatCantBackUpTheSiteFirstStartsItsJobsAgain(): void
    {
        $backup = $this->paths->backups($this->name).'/offsite.tar';
        new Filesystem()->dumpFile($backup, 'backup');
        $this->backupExit = 1;

        try {
            $this->updater()->restoreBackup($this->name, $backup, [], 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored);
        }

        self::assertSame([], $this->oneOffs, 'Nothing restored.');
        self::assertSame([], $this->stopped, 'Its worker runs again.');
    }

    public function testASiteWhoseRestoreWasCutShortIsLeftStoppedAndMarkedFailedAtTheAgentsStart(): void
    {
        // As a crash mid-restore leaves it: stopped, its database maybe half restored, its record there
        $backup = $this->paths->backups($this->name).'/update-x.tar';
        new Filesystem()->dumpFile($this->restoreRecord(), (string) json_encode(['operation' => 'o', 'backup' => $backup]));
        // A release's intent too (a rollback's restore): it isn't put back by itself either
        file_put_contents($this->intentFile(), (string) json_encode(['operation' => 'o', 'what' => 'update', 'image' => 'quire-sites/jane/php-prod', 'image_before' => self::OLD, 'backup' => $backup, 'put_back' => []]));
        $said = [];

        $outcomes = $this->updater()->recoverInterrupted(static function (string $line) use (&$said): void {
            $said[] = $line;
        });

        self::assertSame(Site::FAILED, $this->registry->get($this->name)?->status);
        $outcome = $outcomes['jane'] ?? '';
        self::assertStringContainsString('left stopped', $outcome);
        self::assertStringContainsString($backup, $outcome, 'The backup it was restoring, for a person.');
        self::assertSame([], array_values(array_filter($this->runner->keys(), static fn (string $key): bool => \in_array($key, ['docker compose up', 'docker compose run', 'docker compose exec'], true))), 'Never started on a database half restored.');
        self::assertFileExists($this->restoreRecord(), 'Kept, for whoever looks at it.');
        $operation = $this->operations->latest()[0];
        self::assertSame(['site.recover', 'failed'], [$operation['action'], $operation['status']]);
        self::assertNotEmpty($said);
    }

    public function testWhileItRestoresTheSiteSaysARestoreIsUnderWay(): void
    {
        $this->migrations[self::NEW] = 21;
        $updater = $this->updater();
        $updater->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
        $record = null;
        $this->runner->script['docker compose run'] = function (array $command, ?string $directory, ?string $inputFile) use (&$record): ProcessResult {
            $record = is_file($this->restoreRecord()) ? json_decode((string) file_get_contents($this->restoreRecord()), true) : null;

            /** @var list<string> $arguments */
            $arguments = $command;

            return $this->restore($arguments, $inputFile);
        };

        $updater->undo($this->name, true, 'cli', 'darko', static fn (): null => null);

        self::assertIsArray($record, 'Written before the site stopped.');
        self::assertSame($this->restored[0], $record['backup'] ?? null);
        self::assertFileDoesNotExist($this->restoreRecord(), 'Removed once it answers.');
    }

    private function restoreRecord(): string
    {
        return $this->paths->backups($this->name).'/restore.json';
    }

    private function intentFile(): string
    {
        return $this->paths->backups($this->name).'/release.json';
    }

    public function testUndoingAnUpdateThatRanNoMigrations(): void
    {
        $updater = $this->updater();
        $updater->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        $updater->undo($this->name, false, 'cli', 'darko', static fn (): null => null);

        self::assertSame(self::OLD, $this->running);
        self::assertSame([], $this->restored, 'Code only: nothing lost.');
        self::assertSame('FROM 0.1.0', file_get_contents($this->paths->site($this->name).'/Dockerfile'));
        self::assertStringContainsString('v0.1.0', (string) file_get_contents($this->paths->site($this->name).'/composer.lock'));
        self::assertSame('{"require": {"quire/core": "^0.1"}}', file_get_contents($this->paths->site($this->name).'/composer.json'), 'With its lock, as it was.');
        $keys = $this->runner->keys();
        self::assertSame('docker compose exec', array_last($keys), 'Checked after it started again.');
        self::assertNull($this->updates->undoable($this->name), 'Undone once.');
        self::assertSame(['site.undo', 'succeeded'], [$this->operations->latest()[0]['action'], $this->operations->latest()[0]['status']]);
    }

    public function testAnIncompleteBackupStopsTheUpdate(): void
    {
        // quire:backup wrote it, without a file it couldn't copy (exit 3): no way back to all of it
        $this->backupExit = 3;

        try {
            $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
            self::fail('It was updated without a complete backup.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored);
            self::assertStringContainsString('The backup is incomplete: some stored files aren\'t in it, and an update needs one to go back to.', $e->getMessage());
            self::assertStringContainsString('media:ab/cd.jpg', $e->getMessage(), 'Which files.');
        }

        self::assertSame(self::OLD, $this->running, 'The new version never ran.');
        self::assertSame(self::OLD, $this->tags['quire-sites/jane/php-prod']);
        self::assertNull($this->updates->undoable($this->name));
        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
        $kept = glob($this->paths->backups($this->name).'/update-*.tar');
        self::assertCount(1, false === $kept ? [] : $kept, 'The backup is kept: it\'s the best copy there is.');
    }

    public function testUndoingGoesOnWithAnIncompleteBackupOfTheSiteAsItIs(): void
    {
        $this->migrations[self::NEW] = 21;
        $updater = $this->updater();
        $updater->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
        // Files lost since: stopping would keep the owner from the backup that has them
        $this->backupExit = 3;
        $said = [];

        $updater->undo($this->name, true, 'cli', 'darko', static function (string $step) use (&$said): void {
            $said[] = $step;
        });

        self::assertSame(self::OLD, $this->running);
        self::assertCount(1, $this->restored);
        self::assertStringContainsString('/backups/jane/update-', $this->restored[0]);
        self::assertContains("That backup is incomplete: some stored files aren't in it. media:ab/cd.jpg (missing)", $said, 'As its manifest says.');
        $undo = $this->operations->latest()[0];
        self::assertSame(['site.undo', 'succeeded'], [$undo['action'], $undo['status']]);
        self::assertNotEmpty(array_filter($this->operations->lines($undo['id']), static fn (string $line): bool => str_starts_with($line, '!! That backup is incomplete')), 'In its log too.');
    }

    public function testUndoingPausesItsJobsUntilItsDatabaseIsTheOneItsOldVersionKnows(): void
    {
        $this->migrations[self::NEW] = 21;
        $updater = $this->updater();
        $updater->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
        $this->upServices = [];
        $runs = \count($this->runner->runs);

        $updater->undo($this->name, true, 'cli', 'darko', static fn (): null => null);

        $keys = \array_slice($this->runner->keys(), $runs);
        self::assertLessThan(array_search('docker compose cp', $keys, true), array_search('docker compose stop', $keys, true), 'Paused before its backup.');
        self::assertSame([[]], $this->upServices, 'All of it, once its database is restored.');
        self::assertSame(['worker', 'php'], $this->stoppedAtRestore, 'Nothing of it ran on its database while it was replaced: no job, no request.');
        self::assertSame([], $this->stopped);
        self::assertSame(self::OLD, $this->running);
    }

    public function testUndoingCodeOnlyStartsItAllAtOnce(): void
    {
        $updater = $this->updater();
        $updater->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
        $this->upServices = [];

        $updater->undo($this->name, false, 'cli', 'darko', static fn (): null => null);

        self::assertSame([[]], $this->upServices);
        self::assertSame([], $this->stopped, 'Its jobs run again.');
    }

    public function testUndoingAnUpdateThatChangedTheDatabaseRestoresItsBackupOnlyWhenAllowed(): void
    {
        $this->migrations[self::NEW] = 21;
        $updater = $this->updater();
        $updater->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);

        try {
            $updater->undo($this->name, false, 'cli', 'darko', static fn (): null => null);
            self::fail('Changes would have been lost unasked.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('its changes since are lost', $e->getMessage());
        }

        self::assertSame(self::NEW, $this->running, 'Nothing changed.');

        $updater->undo($this->name, true, 'cli', 'darko', static fn (): null => null);

        self::assertSame(self::OLD, $this->running);
        self::assertCount(1, $this->restored);
        self::assertStringContainsString('/backups/jane/update-', $this->restored[0], 'The backup from before the update.');

        // And the rest of its database, from the dump beside that backup, as its own role, after Quire's
        $restores = array_values(array_filter($this->runner->runs, static fn (array $run): bool => 'docker exec --interactive' === ScriptedRunner::key($run['command'])));
        self::assertCount(1, $restores);
        self::assertSame(substr($this->restored[0], 0, -4).'.database.dump', $restores[0]['inputFile']);
        self::assertContains('--username=site_jane', $restores[0]['command']);
        self::assertSame(['sh', '-c', DatabaseRestore::SCRIPT, 'restore', 'quire', DatabaseRestore::AS_THE_ROLE, '--host=127.0.0.1', '--username=site_jane', '--dbname=site_jane'], \array_slice($restores[0]['command'], -9), 'Whole, Quire\'s schema kept: the script SiteDatabaseRestoreTest runs on a real PostgreSQL.');
        self::assertSame('the-site-password', $restores[0]['env']['PGPASSWORD'] ?? null, 'In the environment, never an argument.');
        $quire = array_key_last(array_filter($this->runner->runs, static fn (array $run): bool => \in_array('quire:restore', $run['command'], true)));
        self::assertGreaterThan($quire, array_search('docker exec --interactive', $this->runner->keys(), true));
    }

    public function testAPackageIsAddedAsAnUpdateIsMade(): void
    {
        // "site:packages jane add …": the same release (backup, build, check, rollback), its own name in the log
        $from = LockTest::lock(['quire/core' => 'v0.1.0']);
        $to = LockTest::lock(['quire/analytics' => 'v0.1.0', 'quire/core' => 'v0.1.0']);
        $workspace = $this->root.'/plan-packages';
        new Filesystem()->mkdir($workspace);
        $json = '{"require": {"quire/analytics": "^0.1", "quire/core": "^0.1"}, "extra": {"quire-server": {"packages": {"quire/analytics": {"third-party": false}}}}}';
        $plan = new UpdatePlan($this->name, $workspace, $from, $to, $json, $from->changesTo($to), [], null, true, [], [], UpdatePlanner::siteFiles($this->paths->site($this->name)), [], 'site.packages', ['action' => 'add', 'package' => 'quire/analytics', 'from' => null, 'to' => 'v0.1.0', 'third_party' => false, 'packages' => 1]);

        $this->updater()->update($plan, false, 'cli', 'darko', static fn (): null => null);

        $site = $this->paths->site($this->name);
        self::assertSame($json, file_get_contents($site.'/composer.json'), 'Its record with it.');
        self::assertSame($to->content, file_get_contents($site.'/composer.lock'));
        self::assertSame('FROM 0.1.0', file_get_contents($site.'/Dockerfile'), 'No skeleton file changes.');
        $logged = $this->operations->latest()[0];
        self::assertSame(['site.packages', 'succeeded'], [$logged['action'], $logged['status']]);
        $raw = $this->connection->fetchOne(\sprintf('SELECT parameters FROM %s.operation WHERE id = ?', $this->schema), [$logged['id']]);
        self::assertIsString($raw);
        $parameters = json_decode($raw, true);
        self::assertIsArray($parameters);
        self::assertSame(['add', 'quire/analytics', false], [$parameters['action'] ?? null, $parameters['package'] ?? null, $parameters['third_party'] ?? null]);
        self::assertNotNull($this->updates->undoable($this->name), 'Undone with "site:undo", as an update is.');
    }

    public function testAPlanIsAppliedOnlyToTheFilesItWasMadeFrom(): void
    {
        $plan = $this->plan();
        file_put_contents($this->paths->site($this->name).'/composer.json', '{"require": {"quire/core": "^0.2"}}');

        $this->expectExceptionMessageIsOrContains('changed since the update was planned');

        try {
            $this->updater()->update($plan, false, 'cli', 'darko', static fn (): null => null);
        } finally {
            self::assertSame([], $this->runner->runs, 'Nothing run.');
            self::assertDirectoryDoesNotExist($plan->workspace, 'The plan is discarded.');
        }
    }

    public function testFilesTheSiteEditedAreNeverOverwrittenUnasked(): void
    {
        $plan = $this->plan([['path' => 'Dockerfile', 'action' => SkeletonFiles::CONFLICT]]);

        try {
            $this->updater()->update($plan, false, 'cli', 'darko', static fn (): null => null);
            self::fail('It wasn\'t refused.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Dockerfile', $e->getMessage());
        }

        self::assertSame([], $this->runner->runs);

        // Kept as the site has it, when asked.
        $this->updater()->update($this->plan([['path' => 'Dockerfile', 'action' => SkeletonFiles::CONFLICT]]), true, 'cli', 'darko', static fn (): null => null);
        self::assertSame('FROM 0.1.0', file_get_contents($this->paths->site($this->name).'/Dockerfile'));
        self::assertSame(self::NEW, $this->running);
    }

    public function testDeployingTheBranchsNewestCommit(): void
    {
        $this->followRepository();

        self::assertSame(self::COMMIT_2, $this->updater()->deploy($this->name, null, 'cli', 'darko', static fn (): null => null));

        self::assertSame([self::COMMIT_2, self::NEW], [$this->checkedOut, $this->running]);
        self::assertSame('FROM '.self::COMMIT_2, file_get_contents($this->paths->site($this->name).'/Dockerfile'));
        self::assertSame(self::COMMIT_2, $this->repositories->of($this->name)['deployed'] ?? null);
        $update = $this->updates->undoable($this->name);
        self::assertSame([SiteUpdates::DEPLOY, self::COMMIT_1, self::COMMIT_2], [$update['kind'] ?? null, $update['commit_before'] ?? null, $update['commit_after'] ?? null]);

        // The folder moves to the commit, it's built while the old commit runs, then swapped.
        $keys = $this->runner->keys();
        self::assertLessThan(array_search('docker compose build', $keys, true), array_search('git reset', $keys, true));
        self::assertLessThan(array_search('docker compose up', $keys, true), array_search('docker compose build', $keys, true));

        // Every Git call fenced, and over SSH with the site's key only.
        foreach ($this->runner->runs as $run) {
            if ('git' === $run['command'][0]) {
                self::assertSame('ssh:https', $run['env']['GIT_ALLOW_PROTOCOL'] ?? null);
                self::assertSame('/dev/null', $run['env']['GIT_CONFIG_GLOBAL'] ?? null);
                self::assertStringContainsString('IdentitiesOnly=yes', (string) ($run['env']['GIT_SSH_COMMAND'] ?? ''));
                self::assertStringContainsString($this->paths->keys($this->name).'/id_ed25519', (string) ($run['env']['GIT_SSH_COMMAND'] ?? ''));
                self::assertContains('core.hooksPath=/dev/null', $run['command']);
                self::assertContains('core.symlinks=false', $run['command']);
            }

            // Where it connects: the address checked, its key still checked by the host's name
            if ('git' === $run['command'][0] && \in_array('fetch', $run['command'], true)) {
                self::assertContains('git@140.82.121.4:me/jane.git', $run['command']);
                self::assertNotContains('git@git.example:me/jane.git', $run['command']);
                self::assertStringContainsString("HostKeyAlias='git.example'", (string) ($run['env']['GIT_SSH_COMMAND'] ?? ''));
            }
        }
        self::assertContains('git fetch', $keys);
    }

    public function testACommitThatDoesntWorkIsRolledBackAndNotTriedAgainByItself(): void
    {
        $this->followRepository();
        $this->healthy = [self::OLD];

        try {
            $this->updater()->deploy($this->name, null, 'cli', 'darko', static fn (): null => null);
            self::fail('It didn\'t fail.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored);
        }

        self::assertSame([self::COMMIT_1, self::OLD], [$this->checkedOut, $this->running], 'The commit and image it had.');
        self::assertSame('FROM '.self::COMMIT_1, file_get_contents($this->paths->site($this->name).'/Dockerfile'));
        $git = $this->repositories->of($this->name);
        self::assertSame([self::COMMIT_1, self::COMMIT_2], [$git['deployed'] ?? null, $git['failed'] ?? null]);
        self::assertSame(Site::RUNNING, $this->registry->get($this->name)?->status);
    }

    public function testACommitWhoseQuireKeepsANewerServerContractIsRolledBack(): void
    {
        $this->followRepository();
        $this->contracts[self::NEW] = ReleaseCheck::CONTRACT + 1;

        try {
            $this->updater()->deploy($this->name, null, 'cli', 'darko', static fn (): null => null);
            self::fail('It was deployed.');
        } catch (UpdateFailed $e) {
            self::assertTrue($e->restored);
            self::assertStringContainsString('update the server first', $e->getMessage());
        }

        self::assertSame([self::COMMIT_1, self::OLD], [$this->checkedOut, $this->running], 'The commit and image it had.');
        self::assertSame(self::COMMIT_2, $this->repositories->of($this->name)['failed'] ?? null, 'Not tried again by itself.');
    }

    public function testACommitItRunsIsntDeployedAgain(): void
    {
        $this->followRepository();
        $this->remote = self::COMMIT_1;

        self::assertNull($this->updater()->deploy($this->name, null, 'cli', 'darko', static fn (): null => null));
        self::assertNotContains('docker compose build', $this->runner->keys());
        self::assertSame([], $this->operations->latest(), 'Nothing to record.');
    }

    public function testAFolderADeployLeftAtItsCommitIsntTakenForWhatRuns(): void
    {
        // A deploy of COMMIT_2 the agent's restart cut short: its folder there, COMMIT_1 still runs.
        $this->followRepository();
        $this->repositories->deployed($this->name, self::COMMIT_1);
        $this->checkedOut = self::COMMIT_2;

        self::assertSame(self::COMMIT_2, $this->updater()->deploy($this->name, null, 'cli', 'darko', static fn (): null => null), 'Built and checked, not "runs that commit already".');
        self::assertContains('docker compose build', $this->runner->keys());
        self::assertSame(self::NEW, $this->running);
        $update = $this->updates->undoable($this->name);
        self::assertSame(self::COMMIT_1, $update['commit_before'] ?? null, 'Undone, it goes back to what ran.');
    }

    public function testOnlyCommitsOfTheBranchAreDeployed(): void
    {
        $this->followRepository();

        try {
            $this->updater()->deploy($this->name, 'dddddddddddddddddddddddddddddddddddddddd', 'cli', 'darko', static fn (): null => null);
            self::fail('A commit off the branch was deployed.');
        } catch (UpdateFailed $e) {
            self::assertStringContainsString('Finding commit dddddddddddd on the branch "main"', $e->getMessage());
        }

        self::assertSame([self::COMMIT_1, self::OLD], [$this->checkedOut, $this->running]);
        self::assertNotContains('docker compose build', $this->runner->keys());

        $this->expectExceptionMessageIsOrContains('isn\'t a commit ID');
        $this->updater()->deploy($this->name, 'HEAD~1', 'cli', 'darko', static fn (): null => null);
    }

    public function testUndoingADeployGoesBackToTheCommitBeforeAndKeepsTheAgentFromRedeployingIt(): void
    {
        $this->followRepository();
        $updater = $this->updater();
        $updater->deploy($this->name, null, 'cli', 'darko', static fn (): null => null);

        $updater->undo($this->name, false, 'cli', 'darko', static fn (): null => null);

        self::assertSame([self::COMMIT_1, self::OLD], [$this->checkedOut, $this->running]);
        $git = $this->repositories->of($this->name);
        self::assertSame([self::COMMIT_1, self::COMMIT_2], [$git['deployed'] ?? null, $git['failed'] ?? null]);

        // The agent asks the repository: its newest commit is the one undone, so nothing happens.
        $this->repositories->setPolling($this->name, true);
        $said = [];
        new GitPoller($this->repositories, $this->git, $updater, 60)->poll(static function (string $line) use (&$said): void {
            $said[] = $line;
        });
        self::assertSame([], $said);
        self::assertSame(self::COMMIT_1, $this->checkedOut);
    }

    public function testTheAgentDeploysNewCommitsOfSitesThatPoll(): void
    {
        $this->followRepository(poll: true);
        $poller = new GitPoller($this->repositories, $this->git, $this->updater(), 60);

        $poller->poll(static fn (): null => null);

        self::assertSame([self::COMMIT_2, self::NEW], [$this->checkedOut, $this->running]);
        $operation = $this->operations->latest()[0];
        self::assertSame(['site.deploy', 'agent', GitPoller::REQUESTER], [$operation['action'], $operation['channel'], $operation['requested_by']]);

        // Asked again only once its interval is over.
        $this->runner->runs = [];
        $poller->poll(static fn (): null => null);
        self::assertSame([], $this->runner->runs);
    }

    public function testASiteInGitModeIsUpdatedInItsRepository(): void
    {
        $this->followRepository();

        $this->expectExceptionMessageIsOrContains('follows a Git repository');
        $this->updater()->update($this->plan(), false, 'cli', 'darko', static fn (): null => null);
    }

    private function followRepository(bool $poll = false): void
    {
        $this->repositories->follow($this->name, new Repository('git@git.example:me/jane.git', 'main'), $poll);
        $this->repositories->deployed($this->name, self::COMMIT_1);
    }

    private function ownTheme(): string
    {
        $site = $this->paths->site($this->name);
        file_put_contents($site.'/composer.json', '{"require": {"quire/core": "^0.1"}, "repositories": [{"type": "path", "url": "themes/*"}]}');
        new Filesystem()->dumpFile($site.'/themes/jane/composer.json', self::THEME);

        return $site.'/themes/jane/composer.json';
    }

    private function planWithOwnTheme(): UpdatePlan
    {
        $plan = $this->plan();

        return new UpdatePlan($plan->site, $plan->workspace, $plan->from, $plan->to, $plan->composerJson, $plan->packages, $plan->skeletonFiles, $plan->skeletonTarget, true, [], [], $plan->siteFiles, own: [
            ['path' => 'themes/jane/composer.json', 'content' => '{"require": {"quire/core": "^0.1.1"}}', 'lines' => [['package' => 'quire/core', 'from' => '^0.1', 'to' => '^0.1.1']]],
        ]);
    }

    /**
     * @param list<array{path: string, action: string}> $skeletonFiles
     */
    private function plan(array $skeletonFiles = [['path' => 'Dockerfile', 'action' => SkeletonFiles::REPLACE]]): UpdatePlan
    {
        $workspace = $this->root.'/plan-'.bin2hex(random_bytes(4));
        new Filesystem()->dumpFile($workspace.'/skeleton-new/Dockerfile', 'FROM 0.1.1');
        $from = LockTest::lock(['quire/core' => 'v0.1.0']);
        $to = LockTest::lock(['quire/core' => 'v0.1.1']);

        return new UpdatePlan($this->name, $workspace, $from, $to, '{"require": {"quire/core": "^0.1.1"}}', $from->changesTo($to), $skeletonFiles, $workspace.'/skeleton-new', true, [], [], UpdatePlanner::siteFiles($this->paths->site($this->name)));
    }

    /**
     * @return array{quire?: array{version: string, reference: null}}
     */
    private function quireReport(): array
    {
        return isset($this->quireVersions[$this->running]) ? ['quire' => ['version' => $this->quireVersions[$this->running], 'reference' => null]] : [];
    }

    private function updater(): SiteUpdater
    {
        $compose = new Compose($this->runner, new ComposePolicy(), new ComposeFiles(), new RuntimeImages($this->runner, new RuntimeFloors($this->connection, $this->schema)), new RuntimeBuilds($this->connection, $this->schema), GateFixture::gate($this->runner, $this->root, 'jane'), GateFixture::builders($this->runner, $this->root));
        $sites = new SiteManager(
            $this->registry,
            $this->operations,
            new SiteLock($this->connection, $this->schema),
            new SkeletonInstaller($this->runner),
            new SiteDatabases($this->connection),
            new SiteFiles(),
            $compose,
            new DomainDirectory($this->paths->domains()),
            $this->paths,
            $this->git,
            $this->repositories,
            $this->keys,
            new SiteDatabaseDumps($this->runner, $compose, GateFixture::TRUSTED),
            GateFixture::links($this->runner, $this->connection, $this->schema),
            new SiteNetworks($this->connection, $this->schema),
            '',
        );

        return new SiteUpdater($this->registry, $this->updates, $this->repositories, $this->operations, new SiteLock($this->connection, $this->schema), $sites, $compose, new Images($this->runner, GateFixture::gate($this->runner, $this->root, 'jane')), $this->git, $this->paths);
    }

    /**
     * @param list<string> $command
     */
    private function restore(array $command, ?string $inputFile): ProcessResult
    {
        // Streamed in: "quire:restore -".
        self::assertSame('-', $command[(int) array_search('quire:restore', $command, true) + 1] ?? null);
        self::assertNotNull($inputFile);

        if ($this->restoreFails && !str_contains($inputFile, 'before-restore')) {
            return ScriptedRunner::failed($command, "The backup is of another version of Quire.\n");
        }

        $this->restored[] = $inputFile;
        $this->stoppedAtRestore = $this->stopped;
        $this->executed = $this->migrations[self::OLD];
        $this->siteExecuted = $this->siteMigrations[self::OLD];

        return ScriptedRunner::ok($command);
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        $directory = $this->paths->site($this->name);
        $build = ['context' => $directory, 'dockerfile' => 'Dockerfile'];

        $subnets = new SiteNetworks($this->connection, $this->schema)->find($this->name) ?? throw new \LogicException('jane has its addresses.');

        return [
            'name' => 'jane',
            'networks' => ['default' => ['name' => 'jane_default', 'ipam' => ['config' => [['subnet' => (string) $subnets->project]]]], 'quire-link-jane' => ['name' => 'quire-link-jane', 'external' => true]],
            'services' => [
                'php' => ['image' => 'quire-sites/jane/php-prod', 'build' => $build, 'cap_drop' => ['ALL'], 'security_opt' => ['no-new-privileges=true'], 'mem_limit' => '536870912', 'pids_limit' => 256, 'networks' => ['default' => null, 'quire-link-jane' => ['aliases' => ['edge.jane.example.quire.internal']]]],
            ] + ($this->withWorker ? [
                'worker' => ['image' => 'quire-sites/jane/php-prod', 'build' => $build, 'cap_drop' => ['ALL'], 'security_opt' => ['no-new-privileges=true'], 'mem_limit' => '536870912', 'pids_limit' => 256, 'networks' => ['default' => null, 'quire-link-jane' => null]],
            ] : []),
        ];
    }

    /**
     * What the running image's quire:about prints instead of its report, from its second run on: the
     * first reads its contract.
     */
    private function afterContract(): ?string
    {
        $runs = $this->aboutRuns[$this->running] = ($this->aboutRuns[$this->running] ?? 0) + 1;

        return $runs > 1 ? $this->aboutAfterContract[$this->running] ?? null : null;
    }
}
