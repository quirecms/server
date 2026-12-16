<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Host;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * gate/admin-group.sh, as the host-setup service runs it at each start, in the host's root: it says
 * who may read the gate's admin socket, by the host's own groups and users (getent, stood in for
 * here), and changes nothing.
 */
final class GateAdminGroupTest extends TestCase
{
    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-gate-admin-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir($this->root.'/bin');
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testItNamesTheGroupAndEveryoneInIt(): void
    {
        $run = $this->adminGroup('59990', "gate-monitor:x:59990:prometheus,alloy\n", "root:x:0:0::/root:/bin/sh\nmonitor:x:998:59990::/nonexistent:/usr/sbin/nologin\n");

        self::assertSame(0, $run->getExitCode());
        self::assertSame("The gate's admin socket (/run/quire-gate/admin/admin.sock: health and metrics) is for the group gate-monitor (ID 59990): alloy, monitor, prometheus.\n", $run->getErrorOutput(), 'Members and users whose own group it is, each once.');
        self::assertSame('', $run->getOutput());
    }

    public function testWithoutAnIdItIs59990(): void
    {
        $run = $this->adminGroup(null, "gate-monitor:x:59990:\n", '');

        self::assertStringContainsString('gate-monitor (ID 59990): no user is in it.', $run->getErrorOutput());
    }

    public function testAnotherGroupWithTheIdIsSaidToHaveAccess(): void
    {
        $run = $this->adminGroup('1000', "dpoposki:x:1000:\n", "dpoposki:x:1000:1000::/home/dpoposki:/bin/bash\n");

        self::assertSame(0, $run->getExitCode());
        self::assertStringContainsString('is for the group dpoposki (ID 1000): dpoposki.', $run->getErrorOutput());
        self::assertStringContainsString('The group with ID 1000 is dpoposki, not gate-monitor: whoever is in it may read the gate\'s health and metrics.', $run->getErrorOutput());
    }

    public function testNoGroupWithTheIdLeavesItToRootAndSaysHowToGiveIt(): void
    {
        $run = $this->adminGroup('59990', null, '');

        self::assertSame(0, $run->getExitCode(), 'The start goes on.');
        self::assertStringContainsString('the group with ID 59990, which this machine doesn\'t have: only root may read it. To let a monitoring user read it: groupadd --gid 59990 gate-monitor', $run->getErrorOutput());
    }

    public function testAnIdThatIsntOneIsSaidAndNothingIsLookedUp(): void
    {
        foreach (['abc', '0', '059990', '4294967295', '99999999999', '-5', '1 2', '1;id'] as $gid) {
            @unlink($this->root.'/asked');
            $run = $this->adminGroup($gid, "x:x:1:\n", '');

            self::assertSame(1, $run->getExitCode(), $gid);
            self::assertStringContainsString('isn\'t a group\'s ID (a number from 1 to 4294967294)', $run->getErrorOutput(), $gid);
            self::assertFileDoesNotExist($this->root.'/asked', 'getent never runs with it.');
        }
    }

    /**
     * @param string|null $group  getent group's answer for the ID, null for none (exit 2, as getent)
     * @param string      $passwd getent passwd's answer
     */
    private function adminGroup(?string $gid, ?string $group, string $passwd): Process
    {
        new Filesystem()->dumpFile($this->root.'/group', $group ?? '');
        new Filesystem()->dumpFile($this->root.'/passwd', $passwd);
        new Filesystem()->dumpFile($this->root.'/bin/getent', <<<SH
            #!/bin/sh
            echo "\$*" >> '{$this->root}/asked'
            case "\$1" in
                group) [ -s '{$this->root}/group' ] || exit 2; cat '{$this->root}/group' ;;
                passwd) cat '{$this->root}/passwd' ;;
            esac
            SH);
        chmod($this->root.'/bin/getent', 0o755);
        $environment = ['PATH' => $this->root.'/bin:/usr/bin:/bin', 'QUIRE_SERVER_GATE_MONITOR_GID' => $gid ?? false];

        $process = new Process(['sh', \dirname(__DIR__, 2).'/gate/admin-group.sh'], null, $environment);
        $process->run();

        return $process;
    }
}
