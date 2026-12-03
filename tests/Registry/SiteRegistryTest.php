<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Registry;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Quire\Server\Process\ProcessResult;
use Quire\Server\Registry\LockBusy;
use Quire\Server\Registry\SiteLock;
use Quire\Server\Registry\SiteRegistry;
use Quire\Server\ServerUpdate\ServerSwap;
use Quire\Server\Site\Domain;
use Quire\Server\Site\Site;
use Quire\Server\Site\SiteName;
use Quire\Server\Tests\ScriptedRunner;
use Symfony\Component\Filesystem\Filesystem;

final class SiteRegistryTest extends RegistryTestCase
{
    public function testSitesWithTheirDomainsPrimaryFirst(): void
    {
        $registry = new SiteRegistry($this->connection, $this->schema);
        $site = $registry->add(new SiteName('jane'), [new Domain('www.jane.example'), new Domain('jane.example')], Site::SHARED_DATABASE, 'jane');

        self::assertSame(Site::CREATING, $site->status);
        self::assertSame(['www.jane.example', 'jane.example'], array_map(strval(...), $site->domains), 'The primary first, as given.');
        self::assertSame([], $registry->servedDomains(), 'Not served while it\'s created.');

        $registry->setStatus($site->name, Site::RUNNING);
        self::assertSame(['jane.example' => 'jane', 'www.jane.example' => 'jane'], $registry->servedDomains());
        self::assertSame(['jane'], array_map(static fn (Site $s): string => $s->name->value, $registry->all()));
    }

    public function testNamesAndDomainsAreTakenOnce(): void
    {
        $registry = new SiteRegistry($this->connection, $this->schema);
        $registry->add(new SiteName('jane'), [new Domain('jane.example')], Site::SHARED_DATABASE, 'jane');

        try {
            $registry->add(new SiteName('jane'), [new Domain('other.example')], Site::SHARED_DATABASE, 'jane');
            self::fail('The name was taken twice.');
        } catch (\DomainException $e) {
            self::assertSame('There\'s already a site named "jane".', $e->getMessage());
        }

        try {
            $registry->add(new SiteName('kim'), [new Domain('kim.example'), new Domain('jane.example')], Site::SHARED_DATABASE, 'kim');
            self::fail('The domain was taken twice.');
        } catch (\DomainException $e) {
            self::assertSame('The domain "jane.example" belongs to the site "jane".', $e->getMessage());
        }

        self::assertNull($registry->get(new SiteName('kim')), 'All or nothing: kim isn\'t half added.');
    }

    public function testAComposeProjectIsOneSitesUntilItsRemoved(): void
    {
        $registry = new SiteRegistry($this->connection, $this->schema);
        // An adopted site keeps its own project's name: here, another site's name.
        $registry->add(new SiteName('blog'), [new Domain('blog.example')], Site::OWN_DATABASE, 'jane');

        try {
            $registry->add(new SiteName('jane'), [new Domain('jane.example')], Site::SHARED_DATABASE, 'jane');
            self::fail('The project was taken twice.');
        } catch (\DomainException $e) {
            self::assertSame('The Compose project "jane" belongs to the site "blog".', $e->getMessage());
        }

        self::assertNull($registry->get(new SiteName('jane')));

        $registry->setStatus(new SiteName('blog'), Site::REMOVED);
        self::assertSame(Site::CREATING, $registry->add(new SiteName('jane'), [new Domain('jane.example')], Site::SHARED_DATABASE, 'jane')->status);
    }

    public function testTheDatabaseHoldsAProjectToOneSite(): void
    {
        // What two agents adding sites at once could get past the check above
        $this->connection->insert($this->schema.'.site', ['name' => 'blog', 'status' => Site::RUNNING, 'database_mode' => Site::OWN_DATABASE, 'project' => 'jane']);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->connection->insert($this->schema.'.site', ['name' => 'jane', 'status' => Site::CREATING, 'database_mode' => Site::SHARED_DATABASE, 'project' => 'jane']);
    }

    public function testARemovedSitesNameAndDomainsAreFreeAgainAndItsHistoryStays(): void
    {
        $registry = new SiteRegistry($this->connection, $this->schema);
        $registry->add(new SiteName('jane'), [new Domain('jane.example')], Site::SHARED_DATABASE, 'jane');
        $registry->setStatus(new SiteName('jane'), Site::REMOVED);

        self::assertSame([], $registry->all());
        self::assertCount(1, $registry->all(withRemoved: true));

        $registry->add(new SiteName('kim'), [new Domain('jane.example')], Site::SHARED_DATABASE, 'kim');
        $again = $registry->add(new SiteName('jane'), [new Domain('jane2.example')], Site::SHARED_DATABASE, 'jane');
        self::assertSame(Site::CREATING, $again->status);
    }

    public function testASitesDomainsChangeAllAtOnceAndOthersStayTheirs(): void
    {
        $registry = new SiteRegistry($this->connection, $this->schema);
        $registry->add(new SiteName('jane'), [new Domain('jane.example'), new Domain('www.jane.example')], Site::SHARED_DATABASE, 'jane');
        $registry->add(new SiteName('kim'), [new Domain('kim.example')], Site::SHARED_DATABASE, 'kim');

        $site = $registry->setDomains(new SiteName('jane'), [new Domain('www.jane.example'), new Domain('jane.test')]);
        self::assertSame(['www.jane.example', 'jane.test'], array_map(static fn (Domain $domain): string => $domain->value, $site->domains), 'The first is the main one.');

        try {
            $registry->setDomains(new SiteName('jane'), [new Domain('jane.test'), new Domain('kim.example')]);
            self::fail('Kim\'s domain was taken.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('"kim.example" belongs to the site "kim"', $e->getMessage());
        }

        self::assertSame(['www.jane.example', 'jane.test'], array_map(static fn (Domain $domain): string => $domain->value, $registry->get(new SiteName('jane'))->domains ?? []), 'All or nothing.');

        $registry->setStatus(new SiteName('kim'), Site::REMOVED);
        $this->expectExceptionMessageIsOrContains('There\'s no site named "kim".');
        $registry->setDomains(new SiteName('kim'), [new Domain('kim.example')]);
    }

    public function testOneOperationAtATimePerSite(): void
    {
        $lock = new SiteLock($this->connection, $this->schema);
        // A second connection: another process, as far as PostgreSQL knows.
        $other = $this->otherConnection();
        $jane = new SiteName('jane');
        $ran = [];

        $schema = $this->schema;
        $lock->run($jane, static function () use ($other, $jane, $schema, &$ran): void {
            $ran[] = 'jane';

            try {
                new SiteLock($other, $schema)->run($jane, static function () use (&$ran): void {
                    $ran[] = 'jane twice';
                });
                self::fail('Two operations ran on one site.');
            } catch (LockBusy $e) {
                self::assertStringContainsString('Something else is being done to the site "jane"', $e->getMessage());
            }

            new SiteLock($other, $schema)->run(new SiteName('kim'), static function () use (&$ran): void {
                $ran[] = 'kim';
            });
        });

        new SiteLock($other, $this->schema)->run($jane, static function () use (&$ran): void {
            $ran[] = 'jane again';
        });

        self::assertSame(['jane', 'kim', 'jane again'], $ran, 'Other sites aren\'t held up; the lock is released afterwards.');
        $other->close();
    }

    /**
     * An update whose start made PostgreSQL again has no lock there any more: its record, with its
     * updater running, refuses every site's operation all the same, as the lock would. Without them,
     * operations run.
     */
    public function testNoOperationRunsWhileAnUpdatesRecordSaysItRunsThoughPostgresqlHoldsNoLock(): void
    {
        $root = sys_get_temp_dir().'/quire-lock-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($root.'/backups/server');
        file_put_contents($root.'/backups/server/swap.json', "{}\n");
        $updater = 'ghcr.io/quirecms/server@sha256:2222222222222222222222222222222222222222222222222222222222222222';
        $runner = new ScriptedRunner(['docker ps' => static function (array $command) use (&$updater): ProcessResult {
            return ScriptedRunner::ok($command, $updater);
        }]);
        $lock = new SiteLock($this->connection, $this->schema, new ServerSwap($runner, 'unix:///gate.sock', $root, 'ghcr.io/quirecms/server@sha256:1111111111111111111111111111111111111111111111111111111111111111'));
        $ran = false;

        try {
            try {
                $lock->run(new SiteName('jane'), static function () use (&$ran): void {
                    $ran = true;
                });
                self::fail('An operation ran during an update.');
            } catch (LockBusy $e) {
                self::assertSame(LockBusy::server()->getMessage(), $e->getMessage());
            }

            self::assertFalse($ran);
            $other = new SiteLock($this->otherConnection(), $this->schema);
            self::assertTrue($other->lockServer(), 'PostgreSQL holds no lock of it: the record alone refused it.');
            $other->unlockServer();

            // The updater gone (the machine stopped mid-update): the record left behind holds nothing
            $updater = '';
            $lock->run(new SiteName('jane'), static function () use (&$ran): void {
                $ran = true;
            });
            self::assertTrue($ran);
        } finally {
            new Filesystem()->remove($root);
        }
    }
}
