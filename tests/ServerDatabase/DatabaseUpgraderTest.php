<?php

declare(strict_types=1);

namespace Quire\Server\Tests\ServerDatabase;

use Doctrine\DBAL\Connection;
use Quire\Server\Backup\BackupSettings;
use Quire\Server\Network\SiteLinks;
use Quire\Server\Operation\OperationLog;
use Quire\Server\Process\ProcessResult;
use Quire\Server\Registry\SiteLock;
use Quire\Server\ServerDatabase\DatabaseCheck;
use Quire\Server\ServerDatabase\DatabaseContainers;
use Quire\Server\ServerDatabase\DatabaseUpgrade;
use Quire\Server\ServerDatabase\DatabaseUpgradeFailed;
use Quire\Server\ServerDatabase\DatabaseUpgrader;
use Quire\Server\ServerUpdate\ServerFolder;
use Quire\Server\ServerUpdate\ServerStack;
use Quire\Server\Site\EnvFile;
use Quire\Server\Tests\Registry\RegistryTestCase;
use Quire\Server\Tests\ScriptedRunner;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Upgrading the server's PostgreSQL, with Docker scripted as it would behave: the major that starts is
 * the one server.env names (if its data is there), each major's data is a folder on the volume, sites
 * are containers that stop and start; and the real files, registry and locks. Above all: what the
 * server runs when something fails, and that the old data is never touched.
 */
final class DatabaseUpgraderTest extends RegistryTestCase
{
    private const string SECRET = 'QUIRE_SERVER_POSTGRES_PASSWORD=s3cret';
    private const string JANE_PHP = 'aaaaaaaaaaaa';
    private const string JANE_WORKER = 'bbbbbbbbbbbb';

    private string $root;
    private string $server;
    private ScriptedRunner $runner;
    private OperationLog $operations;

    /** The major PostgreSQL runs, null when it's stopped */
    private ?int $postgres = 18;
    private bool $agent = true;

    /** @var list<int|string> The data folders on the volume: majors, and those kept aside */
    private array $volume = [18];

    /** @var array<string, bool> Sites' containers on PostgreSQL's network, and whether each runs */
    private array $sites = [self::JANE_PHP => true, self::JANE_WORKER => true];

    /** The major of the PostgreSQL tools in the sites' runtime */
    private int $siteTools = 19;

    /** @var array<string, true> The databases closed to all but superusers */
    private array $closed = [];

    /** The major started beside the server's, if any */
    private ?int $beside = null;

    /** @var list<string> */
    private array $databases = ['quire_server', 'site_jane'];

    private bool $copied = false;
    private bool $copyDiffers = false;
    private bool $rolesDiffer = false;

    /** Whether the upgrade's record was on disk when the agent was first stopped */
    private ?bool $recordedBeforeStopping = null;
    private bool $newMajorFails = false;
    private bool $oldMajorFails = false;
    private string $stillConnected = '';
    private int $postgresTables = 0;
    private int $free = 100 << 30;

    /** @var list<string> */
    private array $said = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/quire-server-database-'.bin2hex(random_bytes(6));
        $this->server = $this->root.'/server';
        $this->operations = new OperationLog($this->connection, $this->schema);
        PostgresImagesTest::release($this->server, [18 => PostgresImagesTest::PG18, 19 => PostgresImagesTest::PG19]);
        new Filesystem()->dumpFile($this->server.'/server.env', "# Mine\n".self::SECRET."\nCOMPOSE_FILE=compose.yaml\n");
        chmod($this->server.'/server.env', 0o600);

        $this->runner = new ScriptedRunner([
            'docker pull --quiet' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'docker compose stop' => function (array $command): ProcessResult {
                $this->recordedBeforeStopping ??= [] !== glob($this->root.'/backups/database/*/upgrade.json');
                $this->agent = false;

                if (\in_array('database', $command, true)) {
                    $this->postgres = null;
                }

                return ScriptedRunner::ok($command);
            },
            'docker compose up' => function (array $command): ProcessResult {
                $major = str_contains((string) EnvFile::read($this->server.'/server.env')->get('COMPOSE_FILE'), 'postgres-19.yaml') ? 19 : 18;

                if (!\in_array($major, $this->volume, true) || (19 === $major && $this->newMajorFails) || (18 === $major && $this->oldMajorFails)) {
                    $this->postgres = null;

                    return ScriptedRunner::failed($command, "container quire-server-database-1 is unhealthy\n");
                }

                $this->postgres = $major;
                // Only the database, or every service
                $this->agent = $this->agent || 'database' !== end($command);

                return ScriptedRunner::ok($command);
            },
            'docker compose exec' => fn (array $command): ProcessResult => match (true) {
                \in_array('server:backups:now', $command, true) => ScriptedRunner::ok($command, "Backed up off the server: jane, the server.\n"),
                \in_array('psql', $command, true) => null === $this->postgres ? ScriptedRunner::failed($command, 'service "database" is not running') : ScriptedRunner::ok($command, $this->server($this->sql($command))),
                default => throw new \LogicException('Unexpected: '.implode(' ', $command)),
            },
            'docker ps --all' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command, "dddddddddddd\n"),
            // The sites' web containers, and their runtime's pg_dump
            'docker ps --format' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command, "jane-php-1\n"),
            'docker exec jane-php-1' => fn (array $command): ProcessResult => ScriptedRunner::ok($command, \sprintf("pg_dump (PostgreSQL) %d.2\n", $this->siteTools)),
            'docker ps --filter' => fn (array $command): ProcessResult => ScriptedRunner::ok($command, implode('', array_map(
                static fn (string $id): string => $id.' jane-'.(self::JANE_PHP === $id ? 'php' : 'worker')."-1 jane\n",
                array_keys(array_filter($this->sites)),
            )).($this->agent ? "cccccccccccc quire-server-agent-1 quire-server\n" : '').(null !== $this->beside ? 'eeeeeeeeeeee '.DatabaseContainers::BESIDE." \n" : '')),
            'docker inspect --format' => fn (array $command): ProcessResult => match (end($command)) {
                'dddddddddddd' => ScriptedRunner::ok($command, "volume quire-server_database_data\n"),
                // PostgreSQL's networks: the server's, jane's link
                SiteLinks::DATABASE => ScriptedRunner::ok($command, "quire-data quire-link-jane \n"),
                DatabaseContainers::BESIDE => null === $this->beside ? ScriptedRunner::failed($command, 'No such object') : ScriptedRunner::ok($command, "true\n"),
                default => throw new \LogicException('Unexpected: '.implode(' ', $command)),
            },
            'docker stop' => function (array $command): ProcessResult {
                foreach ($command as $part) {
                    if (isset($this->sites[$part])) {
                        $this->sites[$part] = false;
                    }
                }

                return ScriptedRunner::ok($command);
            },
            'docker start' => function (array $command): ProcessResult {
                self::assertNotNull($this->postgres, 'Sites start once PostgreSQL runs.');

                foreach ($command as $part) {
                    if (isset($this->sites[$part])) {
                        $this->sites[$part] = true;
                    }
                }

                return ScriptedRunner::ok($command);
            },
            'docker rm --force' => function (array $command): ProcessResult {
                $this->beside = null;

                return ScriptedRunner::ok($command);
            },
            'docker run --rm' => $this->helper(...),
            'docker run --detach' => function (array $command): ProcessResult {
                self::assertNotNull($this->postgres, 'The old major runs while it\'s copied.');
                self::assertSame([], array_filter($this->sites), 'Sites are stopped first.');
                self::assertFalse($this->agent, 'The agent is stopped first.');
                $this->beside = 19;
                $this->volume[] = 19;

                return ScriptedRunner::ok($command, "eeeeeeeeeeee\n");
            },
            'docker exec quire-server-database-upgrade' => fn (array $command): ProcessResult => match (true) {
                \in_array('pg_isready', $command, true) => ScriptedRunner::ok($command),
                default => ScriptedRunner::ok($command, $this->inventory($command)),
            },
            'docker exec --interactive' => function (array $command): ProcessResult {
                self::assertSame([DatabaseContainers::BESIDE, 'sh', '-s', '--', ...$this->databases], \array_slice($command, 3));
                self::assertSame($this->databases, array_keys($this->closed), 'No site connects while it\'s copied.');
                $this->copied = true;

                return ScriptedRunner::ok($command, "Copying the roles\nCopying quire_server\nCopying site_jane\n");
            },
        ]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
        parent::tearDown();
    }

    public function testUpgradingPostgres(): void
    {
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));

        self::assertSame(19, $this->postgres);
        self::assertTrue($this->agent);
        self::assertSame([self::JANE_PHP => true, self::JANE_WORKER => true], $this->sites, 'The sites run again.');
        self::assertSame([18, 19], $this->volume, 'The old data stays.');
        self::assertNull($this->beside);

        // server.env names the new major; the rest as it was, root's only
        $env = (string) file_get_contents($this->server.'/server.env');
        self::assertStringContainsString("# Mine\n".self::SECRET."\n", $env);
        self::assertSame('compose.yaml:database/postgres-19.yaml', EnvFile::read($this->server.'/server.env')->get('COMPOSE_FILE'));
        self::assertSame(0o600, fileperms($this->server.'/server.env') & 0o777);

        $upgrade = $this->upgrader()->latest();
        self::assertInstanceOf(DatabaseUpgrade::class, $upgrade);
        self::assertSame([18, 19, DatabaseUpgrade::DONE, [self::JANE_PHP, self::JANE_WORKER]], [$upgrade->from, $upgrade->to, $upgrade->state, $upgrade->stopped]);
        self::assertInstanceOf(DatabaseUpgrade::class, $this->upgrader()->undoable());

        // The new major: beside the old one on its volume, in its own folder, not under PostgreSQL's alias
        $run = $this->lastRun('docker run --detach');
        self::assertContains('PGDATA=/quire-upgrade/19/docker', $run);
        self::assertContains('quire-server_database_data:/quire-upgrade', $run);
        self::assertContains(PostgresImagesTest::PG19, $run);
        self::assertNotContains('--network-alias', $run);

        // Passwords only by name, from the environment
        foreach ($this->runner->runs as $run) {
            self::assertStringNotContainsString('s3cret', implode(' ', $run['command']));
        }

        self::assertContains('The same in both: the roles and their rights, 2 databases, 3 tables, 5004 rows', $this->said);
        $operation = $this->operations->latest()[0];
        self::assertSame(['server.database-upgrade', 'succeeded', 'darko'], [$operation['action'], $operation['status'], $operation['requested_by']]);
        self::assertSame($this->said, $this->operations->lines($operation['id']));
        self::assertSame([], $this->closed, 'Open to the sites again.');
    }

    public function testEverySiteIsBackedUpOffTheServerFirstWhenThatIsSetUp(): void
    {
        $this->upgrader(new BackupSettings('s3:https://s3.example.com/bucket', 'key', 'secret', 'password', 'us-east-1', 'quire-server', '2', '7 daily'))->upgrade(19, 'cli', 'darko', $this->say(...));

        $keys = $this->runner->keys();
        self::assertLessThan(array_search('docker compose stop', $keys, true), array_search('docker compose exec', $keys, true));
        self::assertContains('  Backed up off the server: jane, the server.', $this->said);
    }

    public function testACopyThatDiffersIsRolledBack(): void
    {
        $this->copyDiffers = true;
        $error = $this->fails('/The copy differs from the original: site_jane: relation quire\.content \(different or added\).*\(the server runs as it was\)/');

        self::assertTrue($error->restored);
        $this->assertRunsAsBefore();
        self::assertNotContains('docker compose stop', \array_slice($this->runner->keys(), (int) array_search('docker exec --interactive', $this->runner->keys(), true)), 'The old major was never stopped.');
    }

    public function testACopyWhoseRolesDifferIsRolledBack(): void
    {
        // Every database the same; a role's password (or rights) not
        $this->rolesDiffer = true;
        $error = $this->fails('/The copy differs from the original: .*site_jane.*\(the server runs as it was\)/s');

        self::assertTrue($error->restored);
        $this->assertRunsAsBefore();
    }

    public function testTheCopyStartsOnlyWithTheRoomItNeeds(): void
    {
        // 70 MB of databases: 125%, and 1 GB more
        $needed = (int) (73400320 * 1.25) + (1 << 30);
        $this->free = $needed - 1;

        try {
            $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
            self::fail('It upgraded without room for the copy.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('The copy needs about', $e->getMessage());
        }

        self::assertNotContains('docker compose stop', $this->runner->keys(), 'Nothing stopped.');
        $this->free = $needed;
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
        self::assertSame(19, $this->postgres, 'Just enough is enough.');
    }

    public function testItsRecordIsWrittenBeforeAnythingStops(): void
    {
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));

        self::assertTrue($this->recordedBeforeStopping, 'A crash once the agent stops is found and put back by the next run.');
    }

    public function testWhatItStopsIsWhatCanReachPostgresButTheServersOwn(): void
    {
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));

        $listing = $this->lastRun('docker ps --filter');
        self::assertSame(['--filter', 'network=quire-data', '--filter', 'network=quire-link-jane'], \array_slice($listing, 2, 4), 'Everything on PostgreSQL\'s networks, whoever started it: sites reach it on their links.');
        self::assertSame([self::JANE_PHP, self::JANE_WORKER], $this->upgrader()->latest()?->stopped, 'Not the agent (stopped on its own), nor the new major beside.');
    }

    public function testANewMajorThatDoesNotStartIsRolledBack(): void
    {
        $this->newMajorFails = true;
        $error = $this->fails('/unhealthy/');

        self::assertTrue($error->restored);
        $this->assertRunsAsBefore();
        self::assertContains('Switching to PostgreSQL 19', $this->said);
    }

    public function testNothingElseMayWriteWhileItIsCopied(): void
    {
        $this->stillConnected = 'someone on site_jane';
        $this->fails('/Something still uses the server\'s PostgreSQL \(someone on site_jane\)/');

        $this->assertRunsAsBefore();
        self::assertFalse($this->copied);
    }

    public function testWhatCannotBeDoneChangesNothing(): void
    {
        foreach ([
            [18, null, 'runs PostgreSQL 18.6 already'],
            [20, null, 'doesn\'t run PostgreSQL 20'],
            [19, fn (): int => $this->postgresTables = 2, '"postgres" holds tables'],
            [19, function (): void {
                $this->postgresTables = 0;
                $this->free = 1 << 20;
            }, 'The copy needs about 1.1 GB on the server and 1.0 MB is left'],
        ] as [$to, $setUp, $message]) {
            $this->runner->runs = [];

            if (null !== $setUp) {
                $setUp();
            }

            try {
                $this->upgrader()->upgrade($to, 'cli', 'darko', $this->say(...));
                self::fail('It upgraded.');
            } catch (\DomainException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }

            self::assertNotContains('docker compose stop', $this->runner->keys());
            self::assertSame('failed', $this->operations->latest()[0]['status']);
        }

        self::assertSame(18, $this->postgres);
        self::assertNull($this->upgrader()->latest());
    }

    public function testWhatIsStillDoneToASiteAfterTheWaitChangesNothing(): void
    {
        $other = $this->busySite();

        try {
            $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
            self::fail('It upgraded.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Something is still being done to a site', $e->getMessage());
        }

        self::assertNotContains('docker compose stop', $this->runner->keys());
        self::assertSame('failed', $this->operations->latest()[0]['status']);
        self::assertNull($this->upgrader()->latest());

        $other->close();
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
        self::assertSame(19, $this->postgres, 'A later try works.');
    }

    public function testASiteAddedWhileItWaitedIsCopiedToo(): void
    {
        $other = $this->busySite();

        $this->upgrader()->upgrade(19, 'cli', 'darko', function (string $line) use ($other): void {
            $this->say($line);

            if (str_starts_with($line, 'Waiting for what is being done to a site')) {
                $this->databases[] = 'site_kim';
                $other->close();
            }
        });

        self::assertSame(19, $this->postgres);
        self::assertNotEmpty(preg_grep('/^The same in both: .* 3 databases/', $this->said), implode("\n", $this->said));
    }

    public function testWhatChangedWhileItWaitedIsCheckedAgain(): void
    {
        $other = $this->busySite();

        try {
            $this->upgrader()->upgrade(19, 'cli', 'darko', function (string $line) use ($other): void {
                if (str_starts_with($line, 'Waiting for what is being done to a site')) {
                    $this->siteTools = 18;
                    $other->close();
                }
            });
            self::fail('It upgraded.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('older than 19', $e->getMessage());
        }

        self::assertNotContains('docker compose stop', $this->runner->keys());
        $free = $this->otherConnection();
        self::assertTrue(new SiteLock($free, $this->schema)->lockServer(), 'It holds the lock no more.');
        $free->close();
    }

    public function testUndoingAnUpgradeWaitsToo(): void
    {
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
        $upgrade = $this->upgrader()->undoable();
        self::assertInstanceOf(DatabaseUpgrade::class, $upgrade);
        $other = $this->busySite();

        try {
            $this->upgrader()->undo($upgrade, 'cli', 'darko', $this->say(...));
            self::fail('It was undone.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Something is still being done to a site', $e->getMessage());
        }

        self::assertSame(19, $this->postgres);
        $this->upgrader()->undo($upgrade, 'cli', 'darko', static function (string $line) use ($other): void {
            if (str_starts_with($line, 'Waiting for what is being done to a site')) {
                $other->close();
            }
        });
        self::assertSame(18, $this->postgres);
    }

    /**
     * Another process works on a site: it holds the server's lock, shared.
     */
    private function busySite(): Connection
    {
        $other = $this->otherConnection();
        $other->fetchOne('SELECT pg_advisory_lock_shared(hashtextextended(?, 0))', [$this->schema.':server']);

        return $other;
    }

    public function testUndoingAnUpgrade(): void
    {
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
        $upgrade = $this->upgrader()->undoable();
        self::assertInstanceOf(DatabaseUpgrade::class, $upgrade);

        $this->upgrader()->undo($upgrade, 'cli', 'darko', $this->say(...));

        self::assertSame(18, $this->postgres);
        self::assertSame('compose.yaml', EnvFile::read($this->server.'/server.env')->get('COMPOSE_FILE'));
        self::assertSame([18, 19], $this->volume, 'What was written to 19 stays until it\'s cleaned.');
        self::assertSame([self::JANE_PHP => true, self::JANE_WORKER => true], $this->sites);
        self::assertTrue($this->agent);
        self::assertSame(DatabaseUpgrade::UNDONE, $this->upgrader()->latest()?->state);
        self::assertNull($this->upgrader()->undoable());
        self::assertSame('server.database-undo', $this->operations->latest()[0]['action']);

        // Upgrading again starts from a fresh copy; what was written to 19 before the undo is kept aside.
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
        self::assertSame(19, $this->postgres);
        $aside = $this->keptAside();
        self::assertMatchesRegularExpression('/^19\.before-\d{8}-\d{6}\z/', $aside);
        self::assertContains(\sprintf('PostgreSQL 19\'s data from an earlier upgrade is kept as "%s" ("--clean" removes it)', $aside), $this->said);
        self::assertSame(['18', $aside], $this->upgrader()->clean('cli', 'darko', $this->say(...)), 'Removed only when asked.');
        self::assertSame([19], $this->volume);
    }

    public function testAnUndoThatFailsGoesForwardAgain(): void
    {
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
        $upgrade = $this->upgrader()->undoable();
        self::assertInstanceOf(DatabaseUpgrade::class, $upgrade);
        $this->oldMajorFails = true;

        try {
            $this->upgrader()->undo($upgrade, 'cli', 'darko', $this->say(...));
            self::fail('It was undone.');
        } catch (DatabaseUpgradeFailed $e) {
            self::assertTrue($e->restored);
            self::assertStringContainsString('unhealthy', $e->getMessage());
        }

        self::assertSame(19, $this->postgres);
        self::assertSame('compose.yaml:database/postgres-19.yaml', EnvFile::read($this->server.'/server.env')->get('COMPOSE_FILE'));
        self::assertSame([18, 19], $this->volume, 'Neither major\'s data is touched.');
        self::assertSame([self::JANE_PHP => true, self::JANE_WORKER => true], $this->sites);
        self::assertTrue($this->agent);
        self::assertSame(DatabaseUpgrade::DONE, $this->upgrader()->latest()?->state, 'It can still be undone.');
    }

    public function testAnUndoWithoutTheOldDataChangesNothing(): void
    {
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
        $upgrade = $this->upgrader()->undoable();
        self::assertInstanceOf(DatabaseUpgrade::class, $upgrade);
        // 18's data is gone (by hand): it can't start
        $this->volume = [19];

        try {
            $this->upgrader()->undo($upgrade, 'cli', 'darko', $this->say(...));
            self::fail('It was undone.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('PostgreSQL 18\'s data isn\'t there any more', $e->getMessage());
        }

        self::assertSame(19, $this->postgres);
        self::assertSame(DatabaseUpgrade::DONE, $this->upgrader()->latest()?->state);
    }

    public function testSitesWhoseToolsAreOlderAreNotUpgradedFrom(): void
    {
        $this->siteTools = 18;

        try {
            $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
            self::fail('It upgraded.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('older than 19 in jane-php-1 (18): their backups would fail', $e->getMessage());
        }

        self::assertSame(18, $this->postgres, 'Nothing changed.');
        self::assertSame([self::JANE_PHP => true, self::JANE_WORKER => true], $this->sites);
    }

    public function testAnUpgradeCutShortIsPutBack(): void
    {
        // The machine restarted while it copied: sites and agent stopped, the new major half filled
        $this->agent = false;
        $this->sites = [self::JANE_PHP => false, self::JANE_WORKER => false];
        $this->beside = 19;
        $this->volume = [18, 19];
        $upgrade = new DatabaseUpgrade(DatabaseUpgrade::directory($this->root).'/20261029-180000-000000', 18, 19, DatabaseUpgrade::COPYING, [self::JANE_PHP, self::JANE_WORKER], new \DateTimeImmutable());
        $upgrade->save();

        try {
            $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
            self::fail('It upgraded.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('--recover', $e->getMessage());
        }

        $this->upgrader()->recover($upgrade, 'cli', 'darko', $this->say(...));

        $this->assertRunsAsBefore();
        self::assertSame('server.database-recover', $this->operations->latest()[0]['action']);
    }

    public function testAnUpgradeCutShortAfterTheSwitchIsFinished(): void
    {
        // server.env names 19, and after the machine restarted the sites ran on it (and wrote to it); the
        // agent didn't start
        $this->agent = false;
        $this->postgres = 19;
        $this->sites = [self::JANE_PHP => true, self::JANE_WORKER => true];
        $this->volume = [18, 19];
        new Filesystem()->dumpFile($this->server.'/server.env', "# Mine\n".self::SECRET."\nCOMPOSE_FILE=compose.yaml:database/postgres-19.yaml\n");
        $upgrade = new DatabaseUpgrade(DatabaseUpgrade::directory($this->root).'/20261029-180000-000000', 18, 19, DatabaseUpgrade::SWITCHED, [self::JANE_PHP, self::JANE_WORKER], new \DateTimeImmutable());
        $upgrade->save();

        $this->upgrader()->recover($upgrade, 'cli', 'darko', $this->say(...));

        self::assertSame(19, $this->postgres, 'Forward, on the major the sites wrote to.');
        self::assertSame([18, 19], $this->volume, 'Nothing removed: 19 holds their writes, 18 is kept for an undo.');
        self::assertStringContainsString('database/postgres-19.yaml', (string) file_get_contents($this->server.'/server.env'));
        self::assertSame([self::JANE_PHP => true, self::JANE_WORKER => true], $this->sites);
        self::assertTrue($this->agent);
        self::assertSame(DatabaseUpgrade::DONE, $this->upgrader()->latest()?->state);
        self::assertSame('server.database-recover', $this->operations->latest()[0]['action']);
        self::assertNotNull($this->upgrader()->undoable(), 'It can still be undone.');
    }

    public function testAnUpgradeCutShortAtTheSwitchIsFinished(): void
    {
        // Cut while switching: server.env names 19, PostgreSQL stopped, sites and agent too
        $this->agent = false;
        $this->postgres = null;
        $this->sites = [self::JANE_PHP => false, self::JANE_WORKER => false];
        $this->volume = [18, 19];
        new Filesystem()->dumpFile($this->server.'/server.env', "# Mine\n".self::SECRET."\nCOMPOSE_FILE=compose.yaml:database/postgres-19.yaml\n");
        $upgrade = new DatabaseUpgrade(DatabaseUpgrade::directory($this->root).'/20261029-180000-000000', 18, 19, DatabaseUpgrade::SWITCHED, [self::JANE_PHP, self::JANE_WORKER], new \DateTimeImmutable());
        $upgrade->save();

        $this->upgrader()->recover($upgrade, 'cli', 'darko', $this->say(...));

        self::assertSame(19, $this->postgres);
        self::assertSame([18, 19], $this->volume);
        self::assertSame([self::JANE_PHP => true, self::JANE_WORKER => true], $this->sites);
        self::assertSame(DatabaseUpgrade::DONE, $this->upgrader()->latest()?->state);
    }

    public function testAnUndoCutShortIsFinished(): void
    {
        $this->agent = false;
        $this->postgres = null;
        $this->sites = [self::JANE_PHP => false, self::JANE_WORKER => true];
        $this->volume = [18, 19];
        new Filesystem()->dumpFile($this->server.'/server.env', "# Mine\n".self::SECRET."\nCOMPOSE_FILE=compose.yaml:database/postgres-19.yaml\n");
        $upgrade = new DatabaseUpgrade(DatabaseUpgrade::directory($this->root).'/20261029-180000-000000', 18, 19, DatabaseUpgrade::UNDOING, [self::JANE_PHP], new \DateTimeImmutable());
        $upgrade->save();

        $this->upgrader()->recover($upgrade, 'cli', 'darko', $this->say(...));

        self::assertSame(18, $this->postgres);
        self::assertSame([18, 19], $this->volume, '19\'s data holds what sites wrote after the upgrade: it stays.');
        self::assertSame([self::JANE_PHP => true, self::JANE_WORKER => true], $this->sites);
        self::assertSame(DatabaseUpgrade::UNDONE, $this->upgrader()->latest()?->state);
    }

    public function testCleaningRemovesTheMajorsThatDoNotRun(): void
    {
        $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));

        self::assertSame(['18'], $this->upgrader()->clean('cli', 'darko', $this->say(...), dryRun: true));
        self::assertSame([18, 19], $this->volume);
        self::assertSame(['18'], $this->upgrader()->clean('cli', 'darko', $this->say(...)));
        self::assertSame([19], $this->volume);
        self::assertSame([], $this->upgrader()->clean('cli', 'darko', $this->say(...)));
        self::assertSame(19, $this->postgres);
    }

    /**
     * The one data folder kept aside on the volume.
     */
    private function keptAside(): string
    {
        $aside = array_values(array_filter($this->volume, \is_string(...)));
        self::assertCount(1, $aside);

        return $aside[0];
    }

    private function assertRunsAsBefore(): void
    {
        self::assertSame(18, $this->postgres);
        self::assertTrue($this->agent);
        self::assertSame([self::JANE_PHP => true, self::JANE_WORKER => true], $this->sites, 'The sites run again.');
        self::assertSame([18], $this->volume, 'The unfinished copy is gone.');
        self::assertNull($this->beside);
        self::assertSame('compose.yaml', EnvFile::read($this->server.'/server.env')->get('COMPOSE_FILE'));
        self::assertSame(DatabaseUpgrade::FAILED, $this->upgrader()->latest()?->state);
    }

    private function fails(string $message): DatabaseUpgradeFailed
    {
        try {
            $this->upgrader()->upgrade(19, 'cli', 'darko', $this->say(...));
            self::fail('It upgraded.');
        } catch (DatabaseUpgradeFailed $e) {
            self::assertMatchesRegularExpression($message, $e->getMessage());
            self::assertSame('failed', $this->operations->latest()[0]['status']);

            return $e;
        }
    }

    private function upgrader(?BackupSettings $backups = null): DatabaseUpgrader
    {
        $runner = $this->runner;

        return new DatabaseUpgrader(
            new ServerFolder($runner, $this->root),
            new ServerStack($runner, 'unix:///var/run/docker.sock', 's3cret'),
            new DatabaseContainers($runner, 'unix:///var/run/docker.sock', 's3cret', static function (): void {}),
            new SiteLock($this->connection, $this->schema, serverWait: 100),
            $this->connection,
            $this->operations,
            $backups ?? new BackupSettings('', '', '', '', 'us-east-1', 'quire-server', '2', '7 daily'),
            $this->root,
            pause: static function (): void {},
        );
    }

    private function say(string $line): void
    {
        $this->said[] = $line;
    }

    /**
     * @return list<string> The arguments of the last command run with that key
     */
    private function lastRun(string $key): array
    {
        $runs = array_values(array_filter($this->runner->runs, static fn (array $run): bool => ScriptedRunner::key($run['command']) === $key));

        return end($runs)['command'] ?? [];
    }

    /**
     * @param list<string> $command
     */
    private function sql(array $command): string
    {
        foreach ($command as $part) {
            if (str_starts_with($part, '--command=')) {
                return substr($part, \strlen('--command='));
            }
        }

        return '';
    }

    /**
     * What the server's PostgreSQL answers.
     */
    /**
     * "ALTER DATABASE <name> CONNECTION LIMIT <n>": 0 closes it to all but superusers.
     */
    private function connectionLimit(string $sql): string
    {
        [, , $database, , , $limit] = explode(' ', $sql) + [5 => ''];

        if ('0' === $limit) {
            $this->closed[$database] = true;
        } else {
            unset($this->closed[$database]);
        }

        return "ALTER DATABASE\n";
    }

    private function server(string $sql): string
    {
        return match (true) {
            str_contains($sql, 'server_version_num') => \sprintf("%d0006 %d.6\n", $this->postgres, $this->postgres),
            DatabaseCheck::DATABASES === $sql => implode('', array_map(static fn (string $name): string => $name."|true\n", $this->databases)),
            DatabaseCheck::POSTGRES_DATABASE === $sql => $this->postgresTables."\n",
            DatabaseCheck::SIZE === $sql => "73400320\n",
            str_starts_with($sql, 'ALTER DATABASE') => $this->connectionLimit($sql),
            str_contains($sql, 'pg_terminate_backend') => "0\n",
            str_contains($sql, 'datconnlimit') => implode("\n", array_keys($this->closed))."\n",
            str_contains($sql, 'pg_stat_activity') => $this->stillConnected."\n",
            default => throw new \LogicException('Unexpected query: '.$sql),
        };
    }

    /**
     * What each major has, as DatabaseCheck lists it (the old one asked through the network).
     *
     * @param list<string> $command
     */
    private function inventory(array $command): string
    {
        $old = \in_array('--host=quire-database', $command, true);

        return match (true) {
            DatabaseCheck::CLUSTER === $this->sql($command) => "role postgres t 7e79\nrole site_jane f ".(!$old && $this->rolesDiffer ? '0000' : '9b22')."\n",
            \in_array('--dbname=quire_server', $command, true) => "relation server.site r rows 1\n",
            default => \sprintf("relation quire.content r rows %d\nrelation quire.user r rows 3\n", !$old && $this->copyDiffers ? 4999 : 5000),
        };
    }

    /**
     * A one-program container on PostgreSQL's volume.
     *
     * @param list<string> $command
     */
    private function helper(array $command): ProcessResult
    {
        $program = $command[(int) array_search('--entrypoint', $command, true) + 1] ?? '';

        if ('rm' === $program) {
            $folder = basename((string) end($command));
            self::assertNotSame((string) $this->postgres, $folder, 'The data of the major that runs is never removed.');
            self::assertNull($this->beside, 'Nothing uses it.');
            $this->volume = array_values(array_filter($this->volume, static fn (int|string $kept): bool => (string) $kept !== $folder));
        }

        if ('mv' === $program) {
            $from = basename($command[\count($command) - 2]);
            self::assertNotSame((string) $this->postgres, $from, 'The data of the major that runs is never moved.');
            $this->volume = [...array_values(array_filter($this->volume, static fn (int|string $kept): bool => (string) $kept !== $from)), basename((string) end($command))];
        }

        return match ($program) {
            'df' => ScriptedRunner::ok($command, \sprintf("Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/sda1 104857600 1048576 %d 2%% /quire-upgrade\n", intdiv($this->free, 1024))),
            'ls' => ScriptedRunner::ok($command, implode("\n", $this->volume)."\nlost+found\n"),
            'rm', 'mv' => ScriptedRunner::ok($command),
            default => throw new \LogicException('Unexpected: '.implode(' ', $command)),
        };
    }
}
