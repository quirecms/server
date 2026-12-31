<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Update;

use Quire\Server\Docker\RuntimeImages;
use Quire\Server\Registry\LockBusy;
use Quire\Server\Registry\RuntimeBuilds;
use Quire\Server\Registry\RuntimeFloors;
use Quire\Server\Registry\SiteGit;
use Quire\Server\Registry\SiteLock;
use Quire\Server\Registry\SiteRegistry;
use Quire\Server\Registry\UpdatePolicies;
use Quire\Server\Site\Domain;
use Quire\Server\Site\ServerPaths;
use Quire\Server\Site\Site;
use Quire\Server\Site\SiteName;
use Quire\Server\Tests\Registry\RegistryTestCase;
use Quire\Server\Tests\ScriptedRunner;
use Quire\Server\Update\AutomaticUpdates;
use Quire\Server\Update\ReleaseCheck;
use Quire\Server\Update\SiteUpdater;
use Quire\Server\Update\UpdatePlanner;

/**
 * A night's run over the sites when an update of the server comes: which sites are still due after it.
 * What it does to a site isn't here (SiteUpdaterTest): without its tools, each one's update fails.
 */
final class AutomaticRunTest extends RegistryTestCase
{
    private UpdatePolicies $policies;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->policies = new UpdatePolicies($this->connection, $this->schema);
        $registry = new SiteRegistry($this->connection, $this->schema);

        foreach (['anna', 'jane', 'kim'] as $name) {
            $registry->add(new SiteName($name), [new Domain($name.'.example')], Site::SHARED_DATABASE, $name);
            $registry->setStatus(new SiteName($name), Site::RUNNING);
        }
    }

    public function testNoSiteIsLookedAtWhileTheServerIsUpdated(): void
    {
        $updater = $this->otherConnection();
        self::assertTrue(new SiteLock($updater, $this->schema)->lockServer());

        self::assertSame([], $this->subject()->run(false, 'agent', static function (): void {}));
        self::assertSame(['anna', 'jane', 'kim'], $this->due());

        $updater->close();
        self::assertCount(3, $this->subject()->run(false, 'agent', static function (): void {}));
        self::assertSame([], $this->due(), 'After it, each once, failed or not.');
    }

    public function testAnUpdateOfTheServerDuringTheRunLeavesTheOtherSitesDue(): void
    {
        $updater = $this->otherConnection();
        $said = [];

        $outcomes = $this->subject()->run(false, 'agent', function (string $line) use ($updater, &$said): void {
            $said[] = $line;

            // anna's is over: the server's update gets its lock
            if (str_starts_with($line, 'anna: failed')) {
                self::assertTrue(new SiteLock($updater, $this->schema)->lockServer());
            }
        });
        $updater->close();

        self::assertSame(['anna'], array_column($outcomes, 'site'));
        self::assertSame(['jane', 'kim'], $this->due());
        self::assertSame('The server is being updated: the sites left are looked at after it', end($said));
    }

    /**
     * The site's own update, refused by the server's that came while it was worked out.
     */
    public function testTheSiteItRefusedIsDueAgain(): void
    {
        $updater = $this->otherConnection();
        // The first thing its update asks of its tools: the server's update comes just then
        $comes = function () use ($updater): never {
            self::assertTrue(new SiteLock($updater, $this->schema)->lockServer());

            throw LockBusy::server();
        };

        $outcomes = $this->subject($comes)->run(false, 'agent', static function (): void {});
        $updater->close();

        self::assertSame(['anna'], array_column($outcomes, 'site'));
        self::assertSame(['anna', 'jane', 'kim'], $this->due());
    }

    /**
     * @return list<string>
     */
    private function due(): array
    {
        return array_map(strval(...), $this->policies->due(0));
    }

    /**
     * @param (\Closure(): never)|null $asked What a site's update meets at once (none: a failure of its own)
     */
    private function subject(?\Closure $asked = null): AutomaticUpdates
    {
        $runner = new ScriptedRunner([]);
        $asked ??= static fn (): never => throw new \RuntimeException('no tools here');

        return new AutomaticUpdates(
            $this->policies,
            new SiteRegistry($this->connection, $this->schema),
            new \ReflectionClass(UpdatePlanner::class)->newLazyGhost($asked),
            new \ReflectionClass(SiteUpdater::class)->newLazyGhost($asked),
            new \ReflectionClass(ReleaseCheck::class)->newLazyGhost($asked),
            new SiteGit($this->connection, $this->schema),
            new RuntimeImages($runner, new RuntimeFloors($this->connection, $this->schema)),
            new RuntimeBuilds($this->connection, $this->schema),
            new ServerPaths(sys_get_temp_dir().'/quire-automatic-none'),
            new SiteLock($this->connection, $this->schema),
            '0',
        );
    }
}
