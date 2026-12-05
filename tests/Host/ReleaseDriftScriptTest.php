<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Host;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * bin/release-drift.sh, as "quire-server status" runs it on the host: the server's files against the
 * record of its release's checksums (.installed-files, written by install.sh and each update), and
 * each running container's files label against the one in the server's compose.yaml. "docker" is a
 * stand-in answering as the real one does: the label's value, or nothing and a failure for a
 * container that isn't there.
 */
final class ReleaseDriftScriptTest extends TestCase
{
    private const string FRONT = 'sha256:fcb8b67b2736daf97986e2ce714957330d81f3ee1ab0fd625f9e8205ccd7b441';
    private const string GATE = 'sha256:f56e9603ad502499d754f06ad73f8527b8622cfb1105df2fa16ef7cfe1413afe';
    private const string DATABASE = 'sha256:47c39798d55d17d94f85a72f8907a7def0aca8aaafb90caf382fb157f676b9ce';

    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/release-drift-'.bin2hex(random_bytes(4));
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->root.'/server/front/Caddyfile', "admin off\n");
        $filesystem->dumpFile($this->root.'/server/gate/yorvogate.yaml', "version: 1\n");
        // The server's compose.yaml's shape: each service's label under its labels, a comment between
        $filesystem->dumpFile($this->root.'/server/compose.yaml', <<<YAML
            name: quire-server
            services:
              front:
                image: caddy
                # The checksums of the release's files it mounts
                labels:
                  org.quirecms.server.files: "{$this->front()}"
              agent:
                image: agent
              gate:
                labels:
                  org.quirecms.server.files: "{$this->gate()}"
              database:
                labels:
                  org.quirecms.server.files: "{$this->database()}"
            volumes:
              front_data:
                labels:
                  org.quirecms.server.files: "sha256:not-a-service"
            YAML);
        $this->record();
        // Each container's label, process and bind mounts, from files of its own (none: not there).
        // What it reads is under proc/<its process>/root, as the host sees a container's files.
        $filesystem->dumpFile($this->root.'/bin/docker', <<<'SH'
            #!/bin/sh
            name=$(eval echo "\${$#}")
            [ -f "$LABELS/$name" ] || { echo; echo "error: no such object: $name" >&2; exit 1; }
            case $3 in
            *Mounts*) cat "$MOUNTS/$name" 2>/dev/null || true ;;
            *State.Pid*) cat "$PIDS/$name" 2>/dev/null || echo 0 ;;
            *) cat "$LABELS/$name" ;;
            esac
            SH);
        chmod($this->root.'/bin/docker', 0o755);
        $this->label('front', self::FRONT);
        $this->label('gate', self::GATE);
        $this->label('database', self::DATABASE);
        // The front door mounts its Caddyfile, and a host file outside the server's folder; the gate,
        // its settings (its image has no shell nor sha256sum: read from the host all the same)
        $filesystem->dumpFile($this->root.'/mounts/quire-server-front-1', $this->root."/server/front/Caddyfile\t/etc/caddy/Caddyfile\n/etc/hostname\t/etc/hostname\n");
        $filesystem->dumpFile($this->root.'/mounts/quire-server-gate-1', $this->root."/server/gate/yorvogate.yaml\t/etc/yorvogate/yorvogate.yaml\n");
        $filesystem->dumpFile($this->root.'/pids/quire-server-front-1', "101\n");
        $filesystem->dumpFile($this->root.'/pids/quire-server-gate-1', "102\n");
        // Mounted as Docker mounts it: the same inode (a hard link here)
        $filesystem->mkdir([$this->root.'/proc/101/root/etc/caddy', $this->root.'/proc/102/root/etc/yorvogate']);
        link($this->root.'/server/front/Caddyfile', $this->root.'/proc/101/root/etc/caddy/Caddyfile');
        link($this->root.'/server/gate/yorvogate.yaml', $this->root.'/proc/102/root/etc/yorvogate/yorvogate.yaml');
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testAServerAsItsReleaseLeftItHasNothingToSay(): void
    {
        self::assertSame('', $this->drift());
    }

    public function testAFileEditedByHandIsNamed(): void
    {
        file_put_contents($this->root.'/server/front/Caddyfile', "# a line\n", \FILE_APPEND);

        self::assertSame("changed front/Caddyfile\n", $this->drift());
    }

    public function testAFileOfTheReleaseThatsGoneIsNamed(): void
    {
        unlink($this->root.'/server/gate/yorvogate.yaml');

        self::assertSame("changed gate/yorvogate.yaml\n", $this->drift());
    }

    public function testWithoutTheRecordTheFilesArentChecked(): void
    {
        unlink($this->root.'/server/.installed-files');
        file_put_contents($this->root.'/server/front/Caddyfile', "# a line\n", \FILE_APPEND);

        self::assertSame('', $this->drift(), 'Not checked: no line, rather than a guess.');
    }

    public function testAContainerWithAnotherLabelIsStale(): void
    {
        $this->label('front', 'sha256:'.str_repeat('0', 64));

        self::assertSame("stale front\n", $this->drift());
    }

    public function testAContainerThatIsntThereIsntStale(): void
    {
        unlink($this->root.'/labels/quire-server-database-1');

        self::assertSame('', $this->drift());
    }

    public function testAContainerReadingAnOldCopyOfAFileIsStale(): void
    {
        // The release's file written anew, as an update writes it: the record matches, its label is the
        // same, and the front door still reads the copy it started with
        unlink($this->root.'/server/front/Caddyfile');
        file_put_contents($this->root.'/server/front/Caddyfile', "admin off\n# the release's own\n");
        $this->record();

        self::assertSame("stale front\n", $this->drift());
    }

    public function testTheGateReadingAnOldCopyOfItsSettingsIsStale(): void
    {
        unlink($this->root.'/server/gate/yorvogate.yaml');
        file_put_contents($this->root.'/server/gate/yorvogate.yaml', "version: 1\n# the release's own\n");
        $this->record();

        self::assertSame("stale gate\n", $this->drift());
    }

    public function testAFileEditedInPlaceIsOnlyAChangedFile(): void
    {
        // The container reads the same inode: what it reads is the host's
        file_put_contents($this->root.'/server/front/Caddyfile', "# a line\n", \FILE_APPEND);

        self::assertSame("changed front/Caddyfile\n", $this->drift());
    }

    public function testAMountOutsideTheServersFolderIsntCompared(): void
    {
        // /etc/hostname: the front door's copy isn't in its root here, and isn't asked for
        self::assertSame('', $this->drift());
        self::assertFileExists('/etc/hostname');
    }

    public function testAContainerWhoseFilesCantBeReadIsntStale(): void
    {
        new Filesystem()->remove($this->root.'/proc');

        self::assertSame('', $this->drift(), 'Not known: no line, rather than a guess.');
    }

    public function testAContainerWithoutAProcessIsntRead(): void
    {
        // Docker's answer for a stopped container: 0, which isn't anyone's view of its files
        new Filesystem()->dumpFile($this->root.'/pids/quire-server-front-1', "0\n");
        new Filesystem()->mkdir($this->root.'/proc/0/root/etc/caddy');
        file_put_contents($this->root.'/proc/0/root/etc/caddy/Caddyfile', "other\n");

        self::assertSame('', $this->drift());
    }

    public function testAContainerWithAnotherLabelIsSaidOnce(): void
    {
        $this->label('front', 'sha256:old');
        unlink($this->root.'/server/front/Caddyfile');
        file_put_contents($this->root.'/server/front/Caddyfile', "other\n");
        $this->record();

        self::assertSame("stale front\n", $this->drift());
    }

    public function testBothAreSaid(): void
    {
        file_put_contents($this->root.'/server/front/Caddyfile', "# a line\n", \FILE_APPEND);
        $this->label('gate', 'sha256:old');

        self::assertSame("changed front/Caddyfile\nstale gate\n", $this->drift());
    }

    public function testAFilesNameIsOnlyEverText(): void
    {
        // A name made to run something if it were evaluated, recorded and then changed
        $name = 'front/$(touch PWNED); `touch PWNED2`';
        new Filesystem()->dumpFile($this->root.'/server/'.$name, "x\n");
        $this->record();
        file_put_contents($this->root.'/server/'.$name, "y\n");

        self::assertSame("changed {$name}\n", $this->drift());
        self::assertFileDoesNotExist($this->root.'/server/PWNED');
        self::assertFileDoesNotExist($this->root.'/server/front/PWNED');
        self::assertFileDoesNotExist($this->root.'/server/PWNED2');
    }

    public function testTheServersOwnComposeFileIsReadAsComposeReadsIt(): void
    {
        copy(\dirname(__DIR__, 2).'/compose.yaml', $this->root.'/server/compose.yaml');
        $this->record();
        $compose = Yaml::parseFile(\dirname(__DIR__, 2).'/compose.yaml');
        self::assertIsArray($compose);
        $services = \is_array($compose['services'] ?? null) ? $compose['services'] : [];

        foreach (['front', 'gate', 'database'] as $service) {
            $definition = \is_array($services[$service] ?? null) ? $services[$service] : [];
            $labels = \is_array($definition['labels'] ?? null) ? $definition['labels'] : [];
            self::assertIsString($labels['org.quirecms.server.files'] ?? null);
            $this->label($service, $labels['org.quirecms.server.files']);
        }

        self::assertSame('', $this->drift(), 'Each running container has its service\'s label.');

        $this->label('database', self::FRONT);
        self::assertSame("stale database\n", $this->drift());
    }

    private function front(): string
    {
        return self::FRONT;
    }

    private function gate(): string
    {
        return self::GATE;
    }

    private function database(): string
    {
        return self::DATABASE;
    }

    private function label(string $service, string $value): void
    {
        new Filesystem()->dumpFile($this->root.'/labels/quire-server-'.$service.'-1', $value."\n");
    }

    /**
     * As install.sh writes it: every file of the release, "checksum  ./path", sorted.
     */
    private function record(): void
    {
        $process = Process::fromShellCommandline('find . -type f ! -name .installed-files -print0 | xargs -0 sha256sum | LC_ALL=C sort > .installed-files', $this->root.'/server');
        $process->mustRun();
    }

    private function drift(): string
    {
        $process = new Process(['sh', '-c', '. "$SCRIPT"; release_drift "$ROOT/server" "$ROOT/proc"'], $this->root.'/server', [
            'SCRIPT' => \dirname(__DIR__, 2).'/bin/release-drift.sh',
            'ROOT' => $this->root,
            'LABELS' => $this->root.'/labels',
            'MOUNTS' => $this->root.'/mounts',
            'PIDS' => $this->root.'/pids',
            'PATH' => $this->root.'/bin:/usr/bin:/bin',
        ]);
        $process->mustRun();

        return $process->getOutput();
    }
}
