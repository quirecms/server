<?php

declare(strict_types=1);

namespace Quire\Server\Operation;

use Quire\Server\Backup\OffsiteBackups;
use Quire\Server\Registry\LockBusy;
use Quire\Server\Registry\SiteLock;

/**
 * The server's turn, for what stops the agent (an update of the server or of PostgreSQL, and undoing
 * them): it waits until nothing is done to a site, a minute at most, and nothing starts on one while
 * it waits. What it waits for may be on no list: the agent's own upkeep of a site takes the site's
 * lock too, for a moment in some of its rounds, and isn't an operation.
 *
 * It doesn't wait for a backup of the whole server: that one takes the lock site by site, and those
 * after the one it waited for would be refused, and left out of the night's backup.
 */
final readonly class ServerTurn
{
    public function __construct(
        private SiteLock $lock,
        private OperationLog $operations,
    ) {
    }

    /**
     * @param \Closure(string): void $log
     *
     * @throws LockBusy When it isn't its turn: nothing is held, and nothing was done
     */
    public function take(\Closure $log): void
    {
        $taken = $this->lock->lockServer(function () use ($log): void {
            $backups = array_intersect($this->operations->running(), [OffsiteBackups::NIGHTLY, OffsiteBackups::ALL]);

            if ([] !== $backups) {
                throw LockBusy::backup(reset($backups));
            }

            $log('Waiting for what is being done to a site to finish (a minute at most)');
        });

        if (!$taken) {
            throw LockBusy::sites();
        }
    }
}
