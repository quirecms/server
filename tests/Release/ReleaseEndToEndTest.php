<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Release;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Whether a tag's own End to end run passed (.github/release-end-to-end.sh), before a release
 * publishes anything: only a run for that very tag counts, the latest one, waited for while it runs.
 * With gh scripted as GitHub answers (its workflow runs API), one answer a call.
 */
final class ReleaseEndToEndTest extends TestCase
{
    private const string TAG = 'v0.7.2';
    private const string COMMIT = '4fe509756a8d3350d958c2894ca64311622440ec';

    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-release-e2e-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir([$this->root.'/bin', $this->root.'/answers']);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testTheTagsPassedRunReleases(): void
    {
        $this->answers([$this->workflowRun(1, self::TAG, 'completed', 'success')]);

        $run = $this->wait();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertStringContainsString('End to end on v0.7.2 passed: https://github.com/quirecms/server/actions/runs/1', $run->getOutput());
    }

    public function testItAsksForThePushRunsOfTheCommit(): void
    {
        $this->answers([$this->workflowRun(1, self::TAG, 'completed', 'success')]);

        $this->wait();

        $call = (string) file_get_contents($this->root.'/calls');
        self::assertStringContainsString('api -X GET repos/quirecms/server/actions/workflows/e2e.yaml/runs -f head_sha='.self::COMMIT.' -f event=push', $call);
    }

    public function testAFailedRunIsRefused(): void
    {
        $this->answers([$this->workflowRun(1, self::TAG, 'completed', 'failure')]);

        $run = $this->wait();

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('End to end on v0.7.2: failure (https://github.com/quirecms/server/actions/runs/1). No release without it', $run->getErrorOutput());
        self::assertSame(1, $this->calls(), 'A finished run isn\'t waited for.');
    }

    public function testACancelledRunIsRefused(): void
    {
        $this->answers([$this->workflowRun(1, self::TAG, 'completed', 'cancelled')]);

        self::assertStringContainsString('End to end on v0.7.2: cancelled', $this->refused());
    }

    public function testTheCandidatesRunOnTheSameCommitDoesntCount(): void
    {
        // A final is tagged on its last candidate's commit: the candidate's run passed, the final's hasn't run
        $this->answers([[$this->workflowRun(1, 'v0.7.2-rc.4', 'completed', 'success')], [$this->workflowRun(1, 'v0.7.2-rc.4', 'completed', 'success')]]);

        self::assertStringContainsString('End to end on v0.7.2: missing (no run)', $this->refused());
    }

    public function testMainsRunDoesntCount(): void
    {
        $this->answers([[$this->workflowRun(1, 'main', 'completed', 'success')], [$this->workflowRun(1, 'main', 'completed', 'success')]]);

        self::assertStringContainsString('End to end on v0.7.2: missing', $this->refused());
    }

    public function testARunOfTheTagOnAnotherCommitDoesntCount(): void
    {
        $this->answers([[$this->workflowRun(1, self::TAG, 'completed', 'success', 'ffffffffffffffffffffffffffffffffffffffff')], [$this->workflowRun(1, self::TAG, 'completed', 'success', 'ffffffffffffffffffffffffffffffffffffffff')]]);

        self::assertStringContainsString('End to end on v0.7.2: missing', $this->refused());
    }

    public function testARunningRunIsWaitedFor(): void
    {
        $this->answers([
            [$this->workflowRun(1, self::TAG, 'queued', null)],
            [$this->workflowRun(1, self::TAG, 'in_progress', null)],
            [$this->workflowRun(1, self::TAG, 'completed', 'success')],
        ]);

        $run = $this->wait(5);

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame(3, $this->calls());
    }

    public function testARunNotStartedYetIsWaitedFor(): void
    {
        $this->answers([[], [$this->workflowRun(1, self::TAG, 'completed', 'success')]]);

        self::assertSame(0, $this->wait(5)->getExitCode());
        self::assertSame(2, $this->calls());
    }

    public function testStillRunningWhenTheWaitEndsIsRefused(): void
    {
        $this->answers([[$this->workflowRun(1, self::TAG, 'in_progress', null)], [$this->workflowRun(1, self::TAG, 'in_progress', null)]]);

        self::assertStringContainsString('End to end on v0.7.2: running', $this->refused());
        self::assertSame(2, $this->calls());
    }

    public function testTheLatestRunOfTheTagCounts(): void
    {
        // Listed newest first, as GitHub does; a later run of the tag replaces an earlier one
        $this->answers([[$this->workflowRun(2, self::TAG, 'completed', 'success', created: '2026-12-04T17:00:00Z'), $this->workflowRun(1, self::TAG, 'completed', 'failure', created: '2026-12-04T16:00:00Z')]]);
        self::assertSame(0, $this->wait()->getExitCode());

        $this->answers([[$this->workflowRun(1, self::TAG, 'completed', 'success', created: '2026-12-04T16:00:00Z'), $this->workflowRun(2, self::TAG, 'completed', 'failure', created: '2026-12-04T17:00:00Z')]]);
        self::assertStringContainsString('failure (https://github.com/quirecms/server/actions/runs/2)', $this->refused());
    }

    public function testGitHubNotAnsweringStopsIt(): void
    {
        $this->answers([]);
        new Filesystem()->dumpFile($this->root.'/answers/1.fail', '');

        $run = $this->wait();

        self::assertNotSame(0, $run->getExitCode());
        self::assertStringNotContainsString('passed', $run->getOutput());
    }

    public function testTheWorkflowRunsItBeforeTheRelease(): void
    {
        $workflow = (string) file_get_contents(\dirname(__DIR__, 2).'/.github/workflows/release.yaml');

        self::assertStringContainsString('run: .github/release-end-to-end.sh "$GITHUB_REF_NAME" "$GITHUB_SHA"', $workflow);
        self::assertStringContainsString("  release:\n    name: Release\n    needs: [signed, end-to-end]\n", $workflow, 'Nothing that can publish runs before it.');
        self::assertMatchesRegularExpression("#  end-to-end:\n(?:    .*\n)*?    permissions:\n      contents: read  \\# the checkout\n      actions: read   \\# the End to end run of this tag\n    steps:#", $workflow, 'It reads, and nothing else.');
    }

    private function refused(): string
    {
        $run = $this->wait();
        self::assertSame(1, $run->getExitCode(), $run->getOutput());
        self::assertSame('', $run->getOutput());

        return $run->getErrorOutput();
    }

    /**
     * A workflow run as GitHub's API lists it.
     *
     * @return array<string, mixed>
     */
    private function workflowRun(int $id, string $branch, string $status, ?string $conclusion, string $sha = self::COMMIT, string $created = '2026-12-04T16:50:00Z'): array
    {
        return ['id' => $id, 'head_branch' => $branch, 'head_sha' => $sha, 'event' => 'push', 'status' => $status, 'conclusion' => $conclusion, 'created_at' => $created, 'html_url' => 'https://github.com/quirecms/server/actions/runs/'.$id];
    }

    /**
     * What gh answers, a call each: the runs it lists (one run alone: the same at every call).
     *
     * @param list<array<string, mixed>>|list<list<array<string, mixed>>> $answers
     */
    private function answers(array $answers): void
    {
        $fs = new Filesystem();
        $fs->remove([$this->root.'/answers', $this->root.'/calls']);
        $fs->mkdir($this->root.'/answers');

        if ([] !== $answers && !array_is_list($answers[0])) {
            $answers = [$answers];
        }

        foreach ($answers as $i => $runs) {
            $fs->dumpFile($this->root.'/answers/'.($i + 1).'.json', json_encode(['total_count' => \count($runs), 'workflow_runs' => $runs], \JSON_THROW_ON_ERROR));
        }
    }

    private function calls(): int
    {
        $calls = file($this->root.'/calls');

        return false === $calls ? 0 : \count($calls);
    }

    private function wait(int $attempts = 2): Process
    {
        $fs = new Filesystem();
        $fs->remove($this->root.'/calls');
        // gh api …: the n-th call's answer, the last one again past the end, or a failure (n.fail)
        $fs->dumpFile($this->root.'/bin/gh', "#!/bin/sh\necho \"\$*\" >> '".$this->root."/calls'\nn=\$(wc -l < '".$this->root."/calls' | tr -d ' ')\n"
            ."[ -e '".$this->root."/answers/'\$n.fail ] && { echo 'HTTP 502' >&2; exit 1; }\n"
            ."while [ \"\$n\" -gt 1 ] && [ ! -e '".$this->root."/answers/'\$n.json ]; do n=\$((n - 1)); done\n"
            ."[ -e '".$this->root."/answers/'\$n.json ] || { echo '{\"total_count\":0,\"workflow_runs\":[]}'; exit 0; }\n"
            ."cat '".$this->root."/answers/'\$n.json\n");
        chmod($this->root.'/bin/gh', 0o755);

        $run = new Process([\dirname(__DIR__, 2).'/.github/release-end-to-end.sh', self::TAG, self::COMMIT], $this->root, [
            'PATH' => $this->root.'/bin:'.getenv('PATH'),
            'GITHUB_REPOSITORY' => 'quirecms/server',
            'E2E_WAIT_ATTEMPTS' => (string) $attempts,
            'E2E_WAIT_SECONDS' => '0',
        ]);
        $run->run();

        return $run;
    }
}
