<?php

declare(strict_types=1);

namespace Quire\Server\Tests\ServerUpdate;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Server\Process\ProcessResult;
use Quire\Server\ServerUpdate\ServerSwap;
use Quire\Server\Tests\ScriptedRunner;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Whether an update of the server runs: its record, and its updater's container, of whichever
 * release's image runs the update.
 */
final class ServerSwapTest extends TestCase
{
    private const string RELEASE = 'ghcr.io/quirecms/server@sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-swap-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->root.'/backups/server');
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testWithoutARecordNothingRunsAndDockerIsntAsked(): void
    {
        $runner = new ScriptedRunner(['docker ps' => static fn (array $command): ProcessResult => ScriptedRunner::failed($command, 'Cannot connect to the Docker daemon')]);
        $swap = new ServerSwap($runner, 'unix:///gate.sock', $this->root, self::RELEASE);

        self::assertFalse($swap->running(), 'A gate that can\'t be reached on an ordinary night holds nothing.');
        self::assertSame([], $swap->problems());
        self::assertSame([], $runner->runs);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function updaters(): iterable
    {
        yield 'the release updated from, of another version than the agent\'s' => ['ghcr.io/quirecms/server@sha256:2222222222222222222222222222222222222222222222222222222222222222', self::RELEASE];
        yield 'a release by its tag' => ['ghcr.io/quirecms/server:0.7.1', self::RELEASE];
        yield 'this server\'s own image, built from a checkout' => ['quire-server-agent', 'quire-server-agent'];
        yield 'from a registry with a port' => ['registry.local:5000/quire/server:dev', 'registry.local:5000/quire/server@sha256:3333333333333333333333333333333333333333333333333333333333333333'];
    }

    #[DataProvider('updaters')]
    public function testARecordAndItsUpdaterRunningIsAnUpdate(string $updater, string $agent): void
    {
        $this->record();
        $runner = $this->listing($updater."\n");

        $swap = new ServerSwap($runner, 'unix:///gate.sock', $this->root, $agent);

        self::assertTrue($swap->running());
        self::assertSame([], $swap->problems(), 'An update that runs is no problem.');
        self::assertSame(['DOCKER_HOST' => 'unix:///gate.sock'], $runner->runs[0]['env']);
        self::assertContains('label=com.docker.compose.project=quire-server', $runner->runs[0]['command']);
        self::assertContains('label=com.docker.compose.service=updater', $runner->runs[0]['command']);
    }

    public function testARecordLeftBehindHoldsNothingAndIsAProblem(): void
    {
        $this->record();
        $swap = new ServerSwap($this->listing(''), 'unix:///gate.sock', $this->root, self::RELEASE);

        self::assertFalse($swap->running(), 'The machine stopped mid-update: backups and deploys go on.');
        self::assertSame(['server.update.cut-short'], array_map(static fn (\Quire\Server\Notify\Problem $problem): string => $problem->key, $swap->problems()));
        self::assertStringContainsString('quire-server update --undo', $swap->problems()[0]->advice);
    }

    /**
     * A container that only takes the updater's labels, of an image that isn't Quire Server's: it
     * would hold every site's work for as long as it runs.
     */
    public function testALookalikeOfAnotherImageIsntTheUpdater(): void
    {
        $this->record();
        $swap = new ServerSwap($this->listing("ghcr.io/someone/server:0.7.1\nalpine\n"), 'unix:///gate.sock', $this->root, self::RELEASE);

        self::assertFalse($swap->running());
    }

    public function testARecordAndADockerThatCantBeAskedHoldsAndIsAProblem(): void
    {
        $this->record();
        $runner = new ScriptedRunner(['docker ps' => static fn (array $command): ProcessResult => ScriptedRunner::failed($command, 'Cannot connect to the Docker daemon')]);
        $swap = new ServerSwap($runner, 'unix:///gate.sock', $this->root, self::RELEASE);

        self::assertTrue($swap->running(), 'It can\'t be told from an update that runs: the work waits.');
        self::assertSame(['server.update.unknown'], array_map(static fn (\Quire\Server\Notify\Problem $problem): string => $problem->key, $swap->problems()));
    }

    private function record(): void
    {
        file_put_contents($this->root.'/backups/server/swap.json', "{\"from\":\"0.7.1\",\"to\":\"0.7.2\"}\n");
    }

    private function listing(string $output): ScriptedRunner
    {
        return new ScriptedRunner(['docker ps' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command, $output)]);
    }
}
