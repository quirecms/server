<?php

declare(strict_types=1);

namespace Quire\Server\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * bin/quire-server itself, with stand-ins for docker, id and sleep: how it starts the updater's
 * commands (update, backups:setup, database:upgrade), one at a time.
 */
final class QuireServerCommandTest extends TestCase
{
    private string $root;
    private string $stubs;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-server-command-'.bin2hex(random_bytes(4));
        $this->stubs = $this->root.'/stubs';
        $filesystem = new Filesystem();
        $filesystem->mirror(__DIR__.'/../bin', $this->root.'/server/bin');
        $filesystem->dumpFile($this->root.'/server/server.env', '');
        // root, as quire-server needs
        $this->stub('id', 'case "$1" in -u) echo 0 ;; *) echo root ;; esac');
        $this->stub('sleep', 'echo sleep >> "$STUBS/calls"');
        // The updater's container: its states, one per "docker inspect" of it, from a file (none when it's used up)
        $this->stub('docker', <<<'SH'
            echo "docker $*" >> "$STUBS/calls"
            case "$*" in
                "inspect --format {{.State.Status}} quire-server-updater")
                    state=$(head -n 1 "$STUBS/states" 2>/dev/null)
                    # One that isn't there: Docker prints an empty line, and fails
                    [ -n "$state" ] || { echo; exit 1; }
                    [ "$(wc -l < "$STUBS/states")" -gt 1 ] && sed -i 1d "$STUBS/states"
                    [ "$state" = none ] && { echo; exit 1; }
                    echo "$state" ;;
                "inspect --format {{range .Config.Cmd}}{{.}} {{end}} quire-server-updater") echo 'bin/console server:database:upgrade --to=19 ' ;;
                "rm --force quire-server-updater") echo none > "$STUBS/states" ;;
                # Listed (also when it has ended) while it exists, as Docker does
                "ps -a --format {{.Names}}") state=$(head -n 1 "$STUBS/states" 2>/dev/null); [ -n "$state" ] && [ "$state" != none ] && echo quire-server-updater ;;
                ps*) ;;
                compose*) echo ran ;;
            esac
            SH);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testWithNoUpdaterTheCommandRuns(): void
    {
        $run = $this->backupsSetup(states: []);

        self::assertTrue($run->isSuccessful(), $run->getErrorOutput());
        self::assertStringContainsString('ran', $run->getOutput());
    }

    public function testAnUpdaterThatEndedAndIsBeingRemovedIsWaitedFor(): void
    {
        // As "compose run --rm" leaves it a moment after the command before ended
        $run = $this->backupsSetup(states: ['exited', 'removing', 'none']);

        self::assertTrue($run->isSuccessful(), $run->getErrorOutput());
        self::assertStringContainsString('ran', $run->getOutput());
        self::assertSame(2, substr_count($this->calls(), "sleep\n"));
        self::assertStringNotContainsString('docker rm', $this->calls(), 'Docker removes it by itself.');
    }

    public function testARunningUpdaterIsRefusedNamingItsCommand(): void
    {
        $run = $this->backupsSetup(states: ['running']);

        self::assertFalse($run->isSuccessful());
        self::assertStringContainsString('quire-server database:upgrade runs already', $run->getErrorOutput());
        self::assertStringNotContainsString('docker compose', $this->calls(), 'Nothing is started.');
    }

    public function testAnUpdaterThatEndedAndStaysIsRemovedAfterHalfAMinute(): void
    {
        $run = $this->backupsSetup(states: ['exited']);

        self::assertTrue($run->isSuccessful(), $run->getErrorOutput());
        self::assertStringContainsString('ran', $run->getOutput());
        self::assertSame(30, substr_count($this->calls(), "sleep\n"));
        self::assertStringContainsString('docker rm --force quire-server-updater', $this->calls());
    }

    public function testAnEndedUpdaterThatCantBeRemovedIsSaid(): void
    {
        $run = $this->backupsSetup(states: ['dead'], removable: false);

        self::assertFalse($run->isSuccessful());
        self::assertStringContainsString('can\'t be removed', $run->getErrorOutput());
        self::assertStringNotContainsString('docker compose', $this->calls());
    }

    /**
     * The gate doesn't start with an admin socket group that isn't an ID, and every operation on Docker
     * goes through it: refused before Compose is asked, for "up" and for "update".
     */
    public function testAGateMonitorGroupThatIsntAnIdStopsUpAndUpdate(): void
    {
        foreach (['up', 'update'] as $command) {
            foreach (['gate-monitor', '0', '059990', '4294967295', '12345678901', '-1', '59990;id', '1 2', '"1 2"', ' 59990', '"59990', '"59990\''] as $gid) {
                new Filesystem()->dumpFile($this->root.'/server/server.env', "QUIRE_SERVER_GATE_MONITOR_GID={$gid}\n");
                @unlink($this->stubs.'/calls');

                $run = $this->quireServer($command);

                self::assertFalse($run->isSuccessful(), $command.' '.$gid);
                // As Compose reads it: one pair of quotes around it taken off, nothing else
                $read = 1 === preg_match('/^(["\'])(.*)\1$/', $gid, $quoted) ? $quoted[2] : $gid;
                self::assertStringContainsString('QUIRE_SERVER_GATE_MONITOR_GID in '.$this->root.'/server/server.env is "'.$read.'": a group\'s ID from 1 to 4294967294 is needed', $run->getErrorOutput(), $gid);
                self::assertStringNotContainsString(' up ', $this->calls(), 'Nothing started.');
                self::assertStringNotContainsString('updater', $this->calls(), 'No updater started.');
            }
        }
    }

    public function testAGateMonitorGroupIdOrNoneStartsTheServer(): void
    {
        foreach (['', 'QUIRE_SERVER_GATE_MONITOR_GID=', 'QUIRE_SERVER_GATE_MONITOR_GID=1', 'QUIRE_SERVER_GATE_MONITOR_GID="59991"', "QUIRE_SERVER_GATE_MONITOR_GID='59992'", 'QUIRE_SERVER_GATE_MONITOR_GID=""', 'QUIRE_SERVER_GATE_MONITOR_GID=4294967294'] as $line) {
            new Filesystem()->dumpFile($this->root.'/server/server.env', $line."\n");
            @unlink($this->stubs.'/calls');

            $this->quireServer('up');

            self::assertStringContainsString('up --detach --wait', $this->calls(), $line);
        }
    }

    /**
     * Who may read the gate's health and metrics is said at "up", not only in host-setup's log: a group
     * with the ID that isn't gate-monitor, or none. It starts either way.
     */
    public function testUpSaysWhenTheIdIsntGateMonitors(): void
    {
        // A server.env with a setting in it, as every server's has
        new Filesystem()->dumpFile($this->root.'/server/server.env', "QUIRE_SERVER_NAME=test\n");

        foreach (['users:x:59990:', '', 'gate-monitor:x:59990:alloy'] as $group) {
            $this->stub('getent', '[ "$1 $2" = "group 59990" ] || exit 2; [ -n "'.$group.'" ] || exit 2; echo "'.$group.'"');
            @unlink($this->stubs.'/calls');

            $run = $this->quireServer('up');

            self::assertStringContainsString('up --detach --wait', $this->calls(), $group.': '.$run->getErrorOutput());
            $said = match ($group) {
                'users:x:59990:' => 'The group with ID 59990 (QUIRE_SERVER_GATE_MONITOR_GID) is users, not gate-monitor',
                '' => 'No group here has the ID 59990 (QUIRE_SERVER_GATE_MONITOR_GID)',
                default => null,
            };

            if (null === $said) {
                self::assertStringNotContainsString('QUIRE_SERVER_GATE_MONITOR_GID', $run->getErrorOutput());
            } else {
                self::assertStringContainsString($said, $run->getErrorOutput());
            }
        }
    }

    public function testStatusTellsTheAgentWhatTheHostFound(): void
    {
        $run = $this->agentCommand('status', edited: true);

        self::assertTrue($run->isSuccessful(), $run->getErrorOutput());
        self::assertStringContainsString('-e QUIRE_SERVER_HOST_DRIFT=changed front/Caddyfile agent bin/console server:status', $this->calls());
    }

    public function testStatusOfAServerAsItsReleaseLeftItTellsNothing(): void
    {
        $run = $this->agentCommand('status', edited: false);

        self::assertTrue($run->isSuccessful(), $run->getErrorOutput());
        self::assertMatchesRegularExpression('/-e QUIRE_SERVER_HOST_DRIFT= agent bin\/console server:status/', $this->calls());
    }

    public function testOtherCommandsDontLookAtTheServersFiles(): void
    {
        $this->agentCommand('site:list', edited: true);

        self::assertMatchesRegularExpression('/-e QUIRE_SERVER_HOST_DRIFT= agent bin\/console server:site:list/', $this->calls());
    }

    /**
     * A command the agent runs, on a server whose front door's Caddyfile was edited by hand or not.
     */
    private function agentCommand(string $command, bool $edited): Process
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->root.'/server/front/Caddyfile', "admin off\n");
        Process::fromShellCommandline('sha256sum ./front/Caddyfile > .installed-files', $this->root.'/server')->mustRun();

        if ($edited) {
            $filesystem->appendToFile($this->root.'/server/front/Caddyfile', "# by hand\n");
        }

        // The agent runs; its containers have no label to compare (none in this compose.yaml)
        $docker = (string) file_get_contents($this->stubs.'/docker');
        file_put_contents($this->stubs.'/docker', str_replace('    ps*) ;;', '    "compose --project-directory '.$this->root.'/server --env-file '.$this->root.'/server/server.env ps --status running --quiet agent") echo agent-id ;;'."\n".'    ps*) ;;', $docker));
        $this->stub('hostname', 'echo host');
        $process = new Process(['sh', $this->root.'/server/bin/quire-server', $command], null, [
            'PATH' => $this->stubs.':'.getenv('PATH'),
            'STUBS' => $this->stubs,
            'QUIRE_SERVER_ROOT' => $this->root,
        ], null, 60);
        $process->run();

        return $process;
    }

    /**
     * quire-server backups:setup, with the updater's container in these states, one per look.
     *
     * @param list<string> $states
     */
    private function backupsSetup(array $states, bool $removable = true): Process
    {
        file_put_contents($this->stubs.'/states', [] === $states ? '' : implode("\n", $states)."\n");

        if (!$removable) {
            // "docker rm" leaves it there
            $docker = (string) file_get_contents($this->stubs.'/docker');
            file_put_contents($this->stubs.'/docker', str_replace('"rm --force quire-server-updater") echo none > "$STUBS/states" ;;', '"rm --force quire-server-updater") exit 1 ;;', $docker));
        }

        $process = new Process(['sh', $this->root.'/server/bin/quire-server', 'backups:setup'], null, [
            'PATH' => $this->stubs.':'.getenv('PATH'),
            'STUBS' => $this->stubs,
            'QUIRE_SERVER_ROOT' => $this->root,
        ], null, 60);
        $process->run();

        return $process;
    }

    private function quireServer(string $command): Process
    {
        $process = new Process(['sh', $this->root.'/server/bin/quire-server', $command], null, [
            'PATH' => $this->stubs.':'.getenv('PATH'),
            'STUBS' => $this->stubs,
            'QUIRE_SERVER_ROOT' => $this->root,
        ], null, 60);
        $process->run();

        return $process;
    }

    private function calls(): string
    {
        return (string) @file_get_contents($this->stubs.'/calls');
    }

    private function stub(string $name, string $body): void
    {
        new Filesystem()->dumpFile($this->stubs.'/'.$name, "#!/bin/sh\n".$body."\n");
        chmod($this->stubs.'/'.$name, 0o755);
    }
}
