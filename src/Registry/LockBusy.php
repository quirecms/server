<?php

declare(strict_types=1);

namespace Quire\Server\Registry;

use Quire\Server\Site\SiteName;

/**
 * An operation was refused because a lock is held: one on a site, by the server's (it's being updated)
 * or the site's own (another operation on it runs); or one on the server, by what is done to its sites.
 * Nothing was done, and the same operation works once the holder is finished, so a caller that may wait
 * tries it again later (SiteOverrides at the agent's start, which an update of the server runs while it
 * holds the server's lock).
 */
final class LockBusy extends \DomainException
{
    public static function server(): self
    {
        return new self('The server is being updated right now; try again when it\'s finished ("quire-server operations").');
    }

    /**
     * To an update of the server (or of PostgreSQL), which waited for it.
     */
    public static function sites(): self
    {
        return new self('Something is still being done to a site: an operation ("quire-server operations" lists it), or the agent\'s own upkeep of a site, which isn\'t listed. Try again in a few minutes.');
    }

    /**
     * To the same, at once: those sites' backups would be refused if it waited.
     */
    public static function backup(string $operation): self
    {
        return new self(\sprintf('A backup of every site runs (%s): try again when it\'s finished ("quire-server operations").', $operation));
    }

    public static function site(SiteName $site): self
    {
        return new self(\sprintf('Something else is being done to the site "%s" right now; try again when it\'s finished.', $site));
    }
}
