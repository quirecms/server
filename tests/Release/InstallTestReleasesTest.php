<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Which releases the install test installs (.github/install-test-releases.sh): the one asked for or the
 * latest, and the last final before it. With gh scripted as GitHub answers (its releases API).
 */
final class InstallTestReleasesTest extends TestCase
{
    /** Newest first by date, as GitHub lists them: 0.8.1 fixed an older minor after 0.9.0 was out */
    private const array RELEASES = ['v0.10.0-rc.1', 'v0.8.1', 'v0.9.0', 'v0.9.0-rc.4', 'v0.8.0', 'v0.8.0-rc.1', 'v0.7.3'];

    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-install-test-releases-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->root.'/bin');
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    #[DataProvider('releases')]
    public function testARelease(string $tag, string $from, string $to): void
    {
        $run = $this->choose($tag, self::RELEASES);

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("from=$from\nto=$to\n", $run->getOutput());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function releases(): iterable
    {
        yield 'none given: the highest final, not the newest one' => ['', '0.8.1', '0.9.0'];
        yield 'a final, not updated to from its own candidate' => ['v0.8.0', '0.7.3', '0.8.0'];
        yield 'a candidate, from the last final' => ['v0.9.0-rc.4', '0.8.1', '0.9.0-rc.4'];
        yield 'numbers, not text: 0.10 is after 0.9' => ['v0.10.0-rc.1', '0.9.0', '0.10.0-rc.1'];
        yield 'a fix of an older minor' => ['v0.8.1', '0.8.0', '0.8.1'];
    }

    #[DataProvider('refused')]
    public function testARefusedTag(string $tag, string $message): void
    {
        $run = $this->choose($tag, [...self::RELEASES, 'nightly']);

        self::assertSame(1, $run->getExitCode());
        self::assertSame('', $run->getOutput());
        self::assertStringContainsString($message, $run->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'no such release' => ['v9.9.9', 'not a published release'];
        yield 'a branch' => ['main', 'not a published release'];
        yield 'a release that is not a version' => ['nightly', 'not a published release'];
        yield 'an option' => ['--help', 'not a published release'];
        yield 'another output smuggled in' => ["v0.9.0\nfrom=0.0.1", 'not a published release'];
        yield 'a command' => ['$(touch pwned)', 'not a published release'];
        yield 'the first release' => ['v0.7.3', 'There is no release before v0.7.3'];
    }

    public function testADraftIsNotARelease(): void
    {
        $run = $this->choose('', ['v0.9.0', 'v0.8.0'], ['v0.10.0']);
        self::assertSame("from=0.8.0\nto=0.9.0\n", $run->getOutput());

        self::assertSame(1, $this->choose('v0.10.0', ['v0.9.0'], ['v0.10.0'])->getExitCode());
    }

    public function testNoReleaseAtAll(): void
    {
        self::assertStringContainsString('There is no release to test.', $this->choose('', [])->getErrorOutput());
    }

    public function testGitHubNotAnsweringStopsIt(): void
    {
        $run = $this->choose('v0.9.0', null);

        self::assertNotSame(0, $run->getExitCode());
        self::assertSame('', $run->getOutput());
    }

    /**
     * @param list<string>|null $tags   Null: GitHub answers with an error
     * @param list<string>      $drafts
     */
    private function choose(string $tag, ?array $tags, array $drafts = []): Process
    {
        $answer = [];

        foreach ([...$drafts, ...$tags ?? []] as $name) {
            $answer[] = ['tag_name' => $name, 'draft' => \in_array($name, $drafts, true), 'prerelease' => str_contains($name, '-')];
        }

        $fs = new Filesystem();
        $fs->dumpFile($this->root.'/answer.json', json_encode($answer, \JSON_THROW_ON_ERROR));
        $fs->dumpFile($this->root.'/bin/gh', null === $tags ? "#!/bin/sh\necho 'HTTP 502' >&2\nexit 1\n" : "#!/bin/sh\ncat '".$this->root."/answer.json'\n");
        chmod($this->root.'/bin/gh', 0o755);

        $run = new Process([\dirname(__DIR__, 2).'/.github/install-test-releases.sh', $tag], $this->root, [
            'PATH' => $this->root.'/bin:'.getenv('PATH'),
            'GITHUB_REPOSITORY' => 'quirecms/server',
        ]);
        $run->run();

        return $run;
    }
}
