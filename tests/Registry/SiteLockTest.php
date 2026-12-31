<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Registry;

use Quire\Server\Registry\LockBusy;
use Quire\Server\Registry\SiteLock;
use Quire\Server\Site\SiteName;
use Symfony\Component\Process\Process;

/**
 * The server's lock against work on sites in another process, in PostgreSQL's own queue.
 */
final class SiteLockTest extends RegistryTestCase
{
    public function testTheServersLockIsWaitedForAndGoesBeforeTheNextSites(): void
    {
        $sites = $this->sitesInTurn(500, 'anna', 'jane', 'kim', 'lea');
        $waited = false;
        $lock = new SiteLock($this->connection, $this->schema, serverWait: 10_000);

        self::assertTrue($lock->lockServer(static function () use (&$waited): void { $waited = true; }));
        self::assertTrue($waited);
        $sites->wait();

        self::assertSame("anna started\njane refused\nkim refused\nlea refused\n", $sites->getOutput(), 'Work on the first is finished; no other site gets in between.');
        $lock->unlockServer();
    }

    public function testAWaitThatIsTooLongHoldsNothing(): void
    {
        $other = $this->otherConnection();
        $other->fetchOne('SELECT pg_advisory_lock_shared(hashtextextended(?, 0))', [$this->schema.':server']);
        $before = $this->connection->fetchOne('SHOW lock_timeout');
        $lock = new SiteLock($this->connection, $this->schema, serverWait: 100);

        self::assertFalse($lock->lockServer());
        self::assertSame($before, $this->connection->fetchOne('SHOW lock_timeout'), 'Only this wait has a limit.');

        $third = $this->otherConnection();
        $ran = [];
        new SiteLock($third, $this->schema)->run(new SiteName('jane'), static function () use (&$ran): void { $ran[] = 'jane'; });
        self::assertSame(['jane'], $ran, 'Work on sites goes on.');
        $third->close();
        $other->close();

        self::assertTrue($lock->lockServer(), 'A later try gets it.');
        self::assertSame($before, $this->connection->fetchOne('SHOW lock_timeout'));
        $lock->unlockServer();
    }

    public function testTheServerIsntFreeWhileItsUpdateWaitsOrRuns(): void
    {
        $agent = new SiteLock($this->connection, $this->schema);
        $site = $this->otherConnection();
        $site->fetchOne('SELECT pg_advisory_lock_shared(hashtextextended(?, 0))', [$this->schema.':server']);
        self::assertTrue($agent->serverFree(), 'Work on a site doesn\'t hold up another\'s.');

        $updater = $this->updaterWaiting();
        self::assertFalse($agent->serverFree(), 'It waits.');

        $site->close();
        $updater->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'updating'));
        self::assertFalse($agent->serverFree(), 'It runs.');

        $updater->stop(0);
        $free = $this->otherConnection();
        self::assertTrue(new SiteLock($free, $this->schema)->lockServer(), 'Asking held nothing.');
        $free->close();
        self::assertTrue($agent->serverFree());
    }

    public function testWhoWaitsMayRefuseTo(): void
    {
        $other = $this->otherConnection();
        $other->fetchOne('SELECT pg_advisory_lock_shared(hashtextextended(?, 0))', [$this->schema.':server']);

        try {
            $this->expectException(LockBusy::class);
            new SiteLock($this->connection, $this->schema)->lockServer(static function (): never { throw LockBusy::sites(); });
        } finally {
            $other->close();
        }
    }

    /**
     * Another process that waits for the server's lock (PostgreSQL has it in the queue), then holds it.
     */
    private function updaterWaiting(): Process
    {
        $process = new Process([\PHP_BINARY, __DIR__.'/fixtures/updater.php', $this->schema]);
        $process->start();
        $waiting = 'SELECT count(*) FROM pg_locks WHERE locktype = \'advisory\' AND NOT granted AND ((classid::bigint << 32) | objid::bigint) = hashtextextended(?, 0)';

        for ($i = 0; $i < 200 && 0 === $this->connection->fetchOne($waiting, [$this->schema.':server']); ++$i) {
            usleep(50_000);
        }

        self::assertSame(1, $this->connection->fetchOne($waiting, [$this->schema.':server']), $process->getErrorOutput());

        return $process;
    }

    private function sitesInTurn(int $milliseconds, string ...$sites): Process
    {
        $process = new Process([\PHP_BINARY, __DIR__.'/fixtures/sites-in-turn.php', $this->schema, (string) $milliseconds, ...$sites]);
        $process->start();
        $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'started'));

        return $process;
    }
}
