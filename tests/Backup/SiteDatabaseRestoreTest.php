<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Backup;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Quire\Server\Database\DatabaseRestore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * The rest of a site's database (all but Quire's schema) restored from its dump, as SiteDatabaseDumps
 * runs it for a site on the server's PostgreSQL: as the site's own role, which owns its database and
 * nothing else, on a real PostgreSQL. An older version's dump over a newer version's database, as the
 * rollback of a failed update or an undo does it.
 */
final class SiteDatabaseRestoreTest extends KernelTestCase
{
    private Connection $admin;
    /** @var array{host?: string, port?: int, password?: string} */
    private array $params;
    private Connection $site;
    private string $role;
    private string $password;
    private string $dump;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $admin = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $admin);
        $this->admin = $admin;
        $url = $_SERVER['DATABASE_URL'] ?? null;
        self::assertIsString($url);
        $this->params = new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url);
        // As SiteDatabases makes a site's: its role, owning its database, with no other right
        $this->role = 'site_restore_test_'.bin2hex(random_bytes(4));
        $this->password = bin2hex(random_bytes(12));
        $this->admin->executeStatement(\sprintf("CREATE ROLE %s LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT PASSWORD '%s'", $this->role, $this->password));
        $this->admin->executeStatement(\sprintf("CREATE DATABASE %s OWNER %1\$s TEMPLATE template0 ENCODING 'UTF8'", $this->role));
        $this->site = DriverManager::getConnection(['dbname' => $this->role, 'user' => $this->role, 'password' => $this->password] + $this->params);
        $this->dump = (string) tempnam(sys_get_temp_dir(), 'site-dump-');
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->site->close();
        $this->admin->executeStatement(\sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', $this->role));
        $this->admin->executeStatement(\sprintf('DROP ROLE IF EXISTS %s', $this->role));
        @unlink($this->dump);
        parent::tearDown();
    }

    public function testWhatANewerVersionAddedIsGoneAndQuiresSchemaIsKept(): void
    {
        // The older version: Quire's schema, and the site's own tables
        $this->site->executeStatement('CREATE SCHEMA quire');
        $this->site->executeStatement('CREATE TABLE quire.setting (name text PRIMARY KEY, value text)');
        $this->site->executeStatement('CREATE TABLE public.post (id int PRIMARY KEY, title text)');
        $this->site->executeStatement("INSERT INTO public.post VALUES (1, 'Before')");
        $this->dumpDatabase();
        // The newer one: a table with a key on an older one, a schema of its own, and changed rows
        $this->site->executeStatement('CREATE TABLE public.comment (id int PRIMARY KEY, post int NOT NULL REFERENCES public.post (id))');
        $this->site->executeStatement('INSERT INTO public.comment VALUES (1, 1)');
        $this->site->executeStatement('CREATE SCHEMA shop');
        $this->site->executeStatement('CREATE TABLE shop.product (id int)');
        $this->site->executeStatement("UPDATE public.post SET title = 'After'");
        // Quire's schema as quire:restore has just put it back: not the dump's to touch
        $this->site->executeStatement("INSERT INTO quire.setting VALUES ('title', 'Restored by Quire')");
        $public = $this->publicSchema();

        $restore = $this->restore($this->dump);

        self::assertTrue($restore->isSuccessful(), $restore->getErrorOutput());
        self::assertNull($this->site->fetchOne("SELECT to_regclass('public.comment')"), 'A table the newer version added is gone, its key on an older one too.');
        self::assertNull($this->site->fetchOne("SELECT to_regnamespace('shop')"), 'A schema the newer version added is gone.');
        self::assertSame(['Before'], $this->site->fetchFirstColumn('SELECT title FROM public.post'));
        self::assertSame(['Restored by Quire'], $this->site->fetchFirstColumn('SELECT value FROM quire.setting'), 'Quire\'s schema is kept as it is.');
        self::assertSame($public, $this->publicSchema(), 'The public schema is made again as PostgreSQL makes it.');
    }

    public function testAnOwnersChoiceOtherThanTheTwoIsRefused(): void
    {
        $restore = new Process(['sh', '-c', DatabaseRestore::SCRIPT, 'restore', 'quire', 'whatever', '--username='.$this->role, '--dbname='.$this->role], null, $this->environment(), '', 60);
        $restore->run();

        self::assertSame(2, $restore->getExitCode());
        self::assertStringContainsString('as-dumped or as-the-role', $restore->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quireDependingOnTheRest(): iterable
    {
        yield 'a key on a table of the site\'s' => ['CREATE TABLE quire.note (post int REFERENCES public.post (id))', 'quire.note'];
        yield 'a default calling a function of the site\'s' => ['CREATE FUNCTION public.one() RETURNS int LANGUAGE sql AS \'SELECT 1\'; CREATE TABLE quire.note (n int DEFAULT public.one())', 'quire.note'];
        yield 'a view of a table of the site\'s' => ['CREATE VIEW quire.note AS SELECT id FROM public.post', 'quire.note'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('quireDependingOnTheRest')]
    public function testWhatInQuiresSchemaDependsOnTheRestIsNeverLostTheRestoreRefuses(string $statement, string $named): void
    {
        $this->site->executeStatement('CREATE SCHEMA quire');
        $this->site->executeStatement('CREATE TABLE public.post (id int PRIMARY KEY)');
        $this->dumpDatabase();
        $this->site->executeStatement('CREATE TABLE public.comment (id int)');
        $this->site->executeStatement($statement);

        $restore = $this->restore($this->dump);

        self::assertFalse($restore->isSuccessful());
        self::assertStringContainsString('Nothing was restored', $restore->getErrorOutput());
        self::assertStringContainsString($named, $restore->getErrorOutput(), 'It says what.');
        self::assertNotNull($this->site->fetchOne("SELECT to_regclass('public.comment')"), 'The database is as it was.');
        self::assertNotNull($this->site->fetchOne("SELECT to_regclass('quire.note')"));
    }

    public function testADumpThatCantBeReadWholeChangesNothing(): void
    {
        $this->site->executeStatement('CREATE TABLE public.post (id int PRIMARY KEY)');
        $this->dumpDatabase();
        $this->site->executeStatement('CREATE TABLE public.comment (id int PRIMARY KEY, post int REFERENCES public.post (id))');
        $whole = (string) file_get_contents($this->dump);
        file_put_contents($this->dump, substr($whole, 0, intdiv(\strlen($whole), 2)));

        $restore = $this->restore($this->dump);

        self::assertFalse($restore->isSuccessful());
        self::assertStringContainsString('nothing was restored', $restore->getErrorOutput());
        self::assertNotNull($this->site->fetchOne("SELECT to_regclass('public.comment')"), 'The database is as it was.');
    }

    public function testASitesDumpIsRestoredAsAnotherSitesRoleForACopyOrAMove(): void
    {
        $this->site->executeStatement('CREATE TABLE public.post (id int PRIMARY KEY, title text)');
        $this->site->executeStatement("INSERT INTO public.post VALUES (1, 'Before')");
        $this->site->executeStatement('GRANT SELECT ON public.post TO PUBLIC');
        $this->dumpDatabase();
        // The copy: a role and database of its own, made as for any new site, Quire's schema restored
        $copy = $this->role.'_copy';
        $this->admin->executeStatement(\sprintf("CREATE ROLE %s LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT PASSWORD '%s'", $copy, $this->password));
        $this->admin->executeStatement(\sprintf("CREATE DATABASE %s OWNER %1\$s TEMPLATE template0 ENCODING 'UTF8'", $copy));
        $site = DriverManager::getConnection(['dbname' => $copy, 'user' => $copy, 'password' => $this->password] + $this->params);

        try {
            $site->executeStatement('CREATE SCHEMA quire');

            $restore = $this->restore($this->dump, $copy);

            self::assertTrue($restore->isSuccessful(), $restore->getErrorOutput());
            self::assertSame(['Before'], $site->fetchFirstColumn('SELECT title FROM public.post'));
            self::assertSame($copy, $site->fetchOne("SELECT tableowner FROM pg_tables WHERE tablename = 'post'"), 'The copy\'s role owns what was restored, not the site\'s.');
            self::assertNull($site->fetchOne("SELECT relacl FROM pg_class WHERE oid = 'public.post'::regclass"), 'No grant of the original comes with it.');
        } finally {
            $site->close();
            $this->admin->executeStatement(\sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', $copy));
            $this->admin->executeStatement(\sprintf('DROP ROLE IF EXISTS %s', $copy));
        }
    }

    private function dumpDatabase(): void
    {
        // As SiteDatabaseDumps makes it
        new Process(['pg_dump', '--username='.$this->role, '--format=custom', '--exclude-schema=quire', '--no-owner', '--no-privileges', '--file='.$this->dump, $this->role], null, $this->environment())->mustRun();
    }

    private function restore(string $dump, ?string $role = null): Process
    {
        $role ??= $this->role;
        $restore = new Process(['sh', '-c', DatabaseRestore::SCRIPT, 'restore', 'quire', DatabaseRestore::AS_THE_ROLE, '--username='.$role, '--dbname='.$role], null, $this->environment(), (string) file_get_contents($dump), 60);
        $restore->run();

        return $restore;
    }

    private function publicSchema(): string
    {
        $public = $this->site->fetchOne("SELECT pg_get_userbyid(nspowner) || ' ' || coalesce(nspacl::text, '') FROM pg_namespace WHERE nspname = 'public'");
        self::assertIsString($public);

        return $public;
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return ['PGHOST' => $this->params['host'] ?? '', 'PGPORT' => (string) ($this->params['port'] ?? 5432), 'PGPASSWORD' => $this->password];
    }
}
