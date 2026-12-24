<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Release;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Whether the install test tested each part (.github/install-test-verdict.sh): a machine that couldn't be
 * used ends its job well, and must never count as a pass. With gh scripted as GitHub answers (its jobs API).
 */
final class InstallTestVerdictTest extends TestCase
{
    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-install-test-verdict-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->root.'/bin');
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testOneMachineIsEnoughForAPart(): void
    {
        $run = $this->verdict([
            $this->job('Update (1)', 'skipped'), $this->job('Update (2)', 'success'), $this->job('Update (3)', 'skipped'),
            $this->job('Fresh install (1)', 'success'), $this->job('Fresh install (2)', 'success'), $this->job('Fresh install (3)', 'success'),
        ]);

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("- Update: tested on 1 of 3 machines.\n- Fresh install: tested on 3 of 3 machines.\n", $run->getOutput());
    }

    public function testAPartWithoutAUsableMachineIsNotTested(): void
    {
        $run = $this->verdict([$this->job('Update (1)', 'success'), $this->job('Fresh install (1)', 'skipped'), $this->job('Fresh install (2)', 'skipped')]);

        self::assertSame(3, $run->getExitCode());
        self::assertStringContainsString('- Update: tested on 1 of 1 machines.', $run->getOutput());
        self::assertStringContainsString('- Fresh install: **NOT TESTED**, none of its 2 machines could be used.', $run->getOutput());
    }

    public function testAPartWithoutJobsIsNotTested(): void
    {
        self::assertSame(3, $this->verdict([$this->job('Update (1)', 'success')])->getExitCode());
        self::assertSame(3, $this->verdict([])->getExitCode());
    }

    public function testOnlyTheTestsOwnStepCounts(): void
    {
        $job = $this->job('Fresh install (1)', 'skipped');
        $job['steps'][] = ['name' => 'Complete job', 'status' => 'completed', 'conclusion' => 'success'];

        self::assertSame(3, $this->verdict([$this->job('Update (1)', 'success'), $job])->getExitCode());
        self::assertSame(3, $this->verdict([$this->job('Update (1)', 'success'), $this->job('Fresh install (1)', 'failure')])->getExitCode());
    }

    public function testGitHubNotAnsweringStopsIt(): void
    {
        $run = $this->verdict(null);

        self::assertNotContains($run->getExitCode(), [0, 3]);
        self::assertSame('', $run->getOutput());
    }

    public function testTheWorkflowNamesWhatItLooksFor(): void
    {
        $workflow = (string) file_get_contents(\dirname(__DIR__, 2).'/.github/workflows/install-test.yaml');

        self::assertStringContainsString('.github/install-test-verdict.sh "$GITHUB_RUN_ID" Update \'Fresh install\'', $workflow);
        self::assertStringContainsString('part: [Update, Fresh install]', $workflow);
        self::assertStringContainsString("    name: \${{ matrix.part }} (\${{ matrix.machine }})\n", $workflow);
        self::assertStringContainsString("      - name: Test the release\n        if: steps.ports.outputs.free == 'yes'\n", $workflow);
        // It runs after the release workflow, by that workflow's name
        self::assertStringContainsString('workflows: [Release]', $workflow);
        self::assertStringContainsString("---\nname: Release\n", (string) file_get_contents(\dirname(__DIR__, 2).'/.github/workflows/release.yaml'));
    }

    /**
     * A job as GitHub's API lists it: one whose test was skipped still succeeds.
     *
     * @return array{name: string, status: string, conclusion: string, steps: list<array{name: string, status: string, conclusion: string}>}
     */
    private function job(string $name, string $test): array
    {
        return ['name' => $name, 'status' => 'completed', 'conclusion' => 'failure' === $test ? 'failure' : 'success', 'steps' => [
            ['name' => 'Whether ports 80 and 443 are free', 'status' => 'completed', 'conclusion' => 'success'],
            ['name' => 'Test the release', 'status' => 'completed', 'conclusion' => $test],
        ]];
    }

    /**
     * @param list<array<string, mixed>>|null $jobs Null: GitHub answers with an error
     */
    private function verdict(?array $jobs): Process
    {
        $fs = new Filesystem();
        $fs->dumpFile($this->root.'/answer.json', json_encode(['total_count' => \count($jobs ?? []), 'jobs' => $jobs ?? []], \JSON_THROW_ON_ERROR));
        $fs->dumpFile($this->root.'/bin/gh', null === $jobs ? "#!/bin/sh\necho 'HTTP 502' >&2\nexit 1\n" : "#!/bin/sh\ncat '".$this->root."/answer.json'\n");
        chmod($this->root.'/bin/gh', 0o755);

        $run = new Process([\dirname(__DIR__, 2).'/.github/install-test-verdict.sh', '1', 'Update', 'Fresh install'], $this->root, [
            'PATH' => $this->root.'/bin:'.getenv('PATH'),
            'GITHUB_REPOSITORY' => 'quirecms/server',
        ]);
        $run->run();

        return $run;
    }
}
