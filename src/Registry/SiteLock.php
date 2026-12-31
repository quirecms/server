<?php

declare(strict_types=1);

namespace Quire\Server\Registry;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Quire\Server\ServerUpdate\ServerSwap;
use Quire\Server\Site\SiteName;

/**
 * One operation at a time per site, across processes: a PostgreSQL advisory lock, released when the
 * operation ends or its connection does (so a crash never leaves a site locked). Operations on sites
 * also share the server's lock, which updating the server takes alone: it never stops the agent while
 * one runs, and none starts while it updates. Nor while an update's record says it runs (ServerSwap): a
 * start of the release that makes PostgreSQL again ends the update's connection, and its lock.
 *
 * Its locks are named in a namespace: the server's own, or a test's (its schema), so tests running
 * side by side against one PostgreSQL don't take each other's.
 */
final readonly class SiteLock
{
    /** PostgreSQL's lock_not_available: lock_timeout ended the wait */
    private const string TIMED_OUT = '55P03';

    public function __construct(
        private Connection $connection,
        private string $namespace = 'quire-server',
        private ?ServerSwap $swap = null,
        /** How long the server's lock is waited for, in milliseconds */
        private int $serverWait = 60_000,
    ) {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T What the operation returns. When the server's lock or the site's is held, it throws
     *           LockBusy instead, and nothing was done
     */
    public function run(SiteName $site, \Closure $operation): mixed
    {
        $key = $this->namespace.':site:'.$site->value;

        if (true === $this->swap?->running()) {
            throw LockBusy::server();
        }

        if (true !== $this->connection->fetchOne('SELECT pg_try_advisory_lock_shared(hashtextextended(?, 0))', [$this->namespace.':server'])) {
            throw LockBusy::server();
        }

        try {
            if (true !== $this->connection->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0))', [$key])) {
                throw LockBusy::site($site);
            }

            try {
                return $operation();
            } finally {
                $this->connection->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
            }
        } finally {
            $this->connection->fetchOne('SELECT pg_advisory_unlock_shared(hashtextextended(?, 0))', [$this->namespace.':server']);
        }
    }

    /**
     * The server's lock, alone: true when no operation on a site runs (and none can start until it's
     * released, or this connection ends). Held by one, it's waited for in PostgreSQL's queue rather than
     * asked for again and again: work that goes from site to site frees it only for an instant in
     * between, and once this waits, run() refuses the next site.
     *
     * @param (\Closure(): void)|null $waiting Called before it waits; it may throw instead
     *
     * @return bool False when it was still held after the wait: nothing is held then
     */
    public function lockServer(?\Closure $waiting = null): bool
    {
        $key = $this->namespace.':server';

        if (true === $this->connection->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0))', [$key])) {
            return true;
        }

        if ($waiting instanceof \Closure) {
            $waiting();
        }

        $before = $this->connection->fetchOne("SELECT current_setting('lock_timeout')");
        $this->connection->fetchOne("SELECT set_config('lock_timeout', ?, false)", [$this->serverWait.'ms']);

        try {
            $this->connection->fetchOne('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$key]);

            return true;
        } catch (DriverException $e) {
            if (self::TIMED_OUT !== $e->getSQLState()) {
                throw $e;
            }

            return false;
        } finally {
            $this->connection->fetchOne("SELECT set_config('lock_timeout', ?, false)", [$before]);
        }
    }

    /**
     * Whether work on sites may start: no update of the server runs, or waits for its lock. For work
     * that goes from site to site and is done once a night: started now, it would find every site
     * refused, and not come back to them before the next.
     *
     * @phpstan-impure Another process may take it between two calls
     */
    public function serverFree(): bool
    {
        if (true === $this->swap?->running()) {
            return false;
        }

        $key = $this->namespace.':server';

        if (true !== $this->connection->fetchOne('SELECT pg_try_advisory_lock_shared(hashtextextended(?, 0))', [$key])) {
            return false;
        }

        $this->connection->fetchOne('SELECT pg_advisory_unlock_shared(hashtextextended(?, 0))', [$key]);

        return true;
    }

    public function unlockServer(): void
    {
        $this->connection->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$this->namespace.':server']);
    }
}
