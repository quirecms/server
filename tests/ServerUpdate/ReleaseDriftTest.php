<?php

declare(strict_types=1);

namespace Quire\Server\Tests\ServerUpdate;

use PHPUnit\Framework\TestCase;
use Quire\Server\ServerUpdate\ReleaseDrift;

/**
 * What the host found for "quire-server status" (bin/release-drift.sh), as the agent says it: only
 * plain paths and the server's own services, whatever else the text holds.
 */
final class ReleaseDriftTest extends TestCase
{
    public function testNothingFoundIsNoProblem(): void
    {
        self::assertSame([], ReleaseDrift::fromHost('')->problems('0.8.0'));
        self::assertSame([], ReleaseDrift::fromHost("\n\n")->problems('0.8.0'));
    }

    public function testAFileEditedByHandIsSaidWithHowToPutTheReleasesBack(): void
    {
        $problems = ReleaseDrift::fromHost("changed front/Caddyfile\nchanged gate/yorvogate.yaml")->problems('0.8.0');

        self::assertCount(1, $problems);
        self::assertSame('The server\'s files differ from its release\'s: front/Caddyfile, gate/yorvogate.yaml', $problems[0]['summary']);
        self::assertSame('Edited by hand? Put them back as the release has them: https://github.com/quirecms/server/tree/v0.8.0. Then status names a container still reading the old copy, to be made again.', $problems[0]['advice'], 'No command puts them back: an update to the version it runs does nothing.');
    }

    public function testOneFileIsLinkedAtTheRelease(): void
    {
        $problems = ReleaseDrift::fromHost('changed front/Caddyfile')->problems('0.8.1-rc.2');

        self::assertStringContainsString('Put it back as the release has it: https://github.com/quirecms/server/blob/v0.8.1-rc.2/front/Caddyfile.', $problems[0]['advice']);
    }

    public function testABuildFromACheckoutIsPutBackFromIt(): void
    {
        $problems = ReleaseDrift::fromHost('changed front/Caddyfile')->problems('dev');

        self::assertStringContainsString('Put it back as the checkout it was installed from has it.', $problems[0]['advice']);
        self::assertStringNotContainsString('github.com', $problems[0]['advice']);
    }

    public function testAContainerWithAnotherLabelIsMadeAgainWithUp(): void
    {
        $problems = ReleaseDrift::fromHost("stale front\nstale database")->problems('0.8.0');

        self::assertSame(['The front door runs with other files than the server\'s', 'PostgreSQL runs with other files than the server\'s'], array_column($problems, 'summary'));
        self::assertSame('"quire-server up --force-recreate front" makes it again with them (it reads them anyway from its next start: a restart, the machine\'s).', $problems[0]['advice'], 'Made again even when its configuration is the same: a file written anew leaves its label as it was.');
        self::assertSame('"quire-server up --force-recreate database" makes it again with them (it reads them anyway from its next start: a restart, the machine\'s).', $problems[1]['advice']);
    }

    public function testManyFilesAreCounted(): void
    {
        $lines = implode("\n", array_map(static fn (int $i): string => 'changed f'.$i, range(1, 14)));

        self::assertStringEndsWith('f10 and 4 more', ReleaseDrift::fromHost($lines)->problems('0.8.0')[0]['summary']);
    }

    public function testOnlyPlainPathsAndTheServersServicesAreShown(): void
    {
        $drift = ReleaseDrift::fromHost(implode("\n", [
            'changed front/Caddyfile',
            'changed ../../etc/passwd',
            'changed <error>bold</error>',
            'changed $(reboot)',
            'changed front/Caddyfile; rm -rf /',
            "changed a\x1b[31mred",
            'changed '.str_repeat('a', 201),
            'stale agent',
            'stale Front',
            'stale front extra',
            'removed front/Caddyfile',
            'changed front/Caddyfile',
        ]));

        self::assertSame(['front/Caddyfile'], $drift->changed);
        self::assertSame([], $drift->stale);
    }
}
