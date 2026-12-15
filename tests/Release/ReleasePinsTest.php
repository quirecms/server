<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Release;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Whether a release runs a released YorvoGate (.github/release-pins.sh): the Dockerfile and
 * compose.yaml name the same version, by digest, and it isn't a pre-release. A release candidate is
 * held to it too, since a final is promoted from its candidate's image.
 */
final class ReleasePinsTest extends TestCase
{
    private const string DIGEST = 'sha256:7cd0c33e38e1a8b4e9e26882abaf26f86e12eded44912bce8aa0767c5d76e9af';
    private const string OTHER = 'sha256:f6314acde09b7a8292ae9c9571c219f03eecdc0f284a1a4a3e81d53e7e14f19e';

    private string $root;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-release-pins-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->root);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testAReleasedVersionByDigestIsAccepted(): void
    {
        $this->pin('0.5.2@'.self::DIGEST);

        $run = $this->check();

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("yorvogate=0.5.2\n", $run->getOutput());
    }

    public function testTheServersOwnFilesPass(): void
    {
        $run = $this->check(\dirname(__DIR__, 2));

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
    }

    public function testAReleaseCandidateIsRefused(): void
    {
        $this->pin('0.5.2-rc.1@'.self::OTHER);

        self::assertStringContainsString('YorvoGate 0.5.2-rc.1 is a pre-release: a release runs a released YorvoGate.', $this->refused());
    }

    public function testAnyPreReleaseIsRefused(): void
    {
        $this->pin('0.6.0-beta@'.self::DIGEST);

        self::assertStringContainsString('YorvoGate 0.6.0-beta is a pre-release', $this->refused());
    }

    public function testAPinWithoutADigestIsRefused(): void
    {
        $this->pin('0.5.2');

        self::assertStringContainsString('isn\'t pinned by digest', $this->refused());
    }

    public function testTwoPinsThatDifferAreRefused(): void
    {
        $this->pin('0.5.2@'.self::DIGEST, compose: '0.5.1@'.self::OTHER);

        self::assertStringContainsString('The Dockerfile and compose.yaml run different YorvoGates', $this->refused());
    }

    public function testTheSameVersionByAnotherDigestIsRefused(): void
    {
        $this->pin('0.5.2@'.self::DIGEST, compose: '0.5.2@'.self::OTHER);

        self::assertStringContainsString('The Dockerfile and compose.yaml run different YorvoGates', $this->refused());
    }

    public function testASecondDifferingReferenceInAFileIsRefused(): void
    {
        $this->pin('0.5.2@'.self::DIGEST);
        new Filesystem()->appendToFile($this->root.'/compose.yaml', "  second-gate:\n    image: ghcr.io/yorvolabs/yorvogate:0.5.2-rc.1@".self::OTHER."\n");

        self::assertStringContainsString('compose.yaml names more than one YorvoGate', $this->refused());
    }

    public function testAGoodPinInACommentAboveAPreReleaseIsRefused(): void
    {
        new Filesystem()->dumpFile($this->root.'/Dockerfile', '# Was ghcr.io/yorvolabs/yorvogate:0.5.2@'.self::DIGEST."\nFROM ghcr.io/yorvolabs/yorvogate:0.5.2-rc.1@".self::OTHER." AS yorvogate\n");
        new Filesystem()->dumpFile($this->root.'/compose.yaml', "services:\n  gate:\n    # ghcr.io/yorvolabs/yorvogate:0.5.2@".self::DIGEST."\n    image: ghcr.io/yorvolabs/yorvogate:0.5.2-rc.1@".self::OTHER."\n");

        self::assertStringContainsString('YorvoGate 0.5.2-rc.1 is a pre-release', $this->refused());
    }

    public function testNoPinIsRefused(): void
    {
        new Filesystem()->dumpFile($this->root.'/Dockerfile', "FROM alpine:3.22\n");
        new Filesystem()->dumpFile($this->root.'/compose.yaml', "services: {}\n");

        self::assertStringContainsString('The Dockerfile names no YorvoGate image', $this->refused());
    }

    public function testTheReleaseChecksItBeforeAnythingIsBuilt(): void
    {
        $workflow = (string) file_get_contents(\dirname(__DIR__, 2).'/.github/workflows/release.yaml');

        self::assertStringContainsString('run: .github/release-pins.sh .', $workflow);
        self::assertLessThan(strpos($workflow, '- name: Where the image comes from'), strpos($workflow, '.github/release-pins.sh'), 'Before the image is built or promoted.');
    }

    private function pin(string $dockerfile, ?string $compose = null): void
    {
        new Filesystem()->dumpFile($this->root.'/Dockerfile', "FROM golang:1.27 AS build\nFROM ghcr.io/yorvolabs/yorvogate:$dockerfile AS yorvogate\nFROM alpine:3.22\n");
        new Filesystem()->dumpFile($this->root.'/compose.yaml', "services:\n  gate:\n    image: ghcr.io/yorvolabs/yorvogate:".($compose ?? $dockerfile)."\n");
    }

    private function refused(): string
    {
        $run = $this->check();
        self::assertSame(1, $run->getExitCode(), $run->getOutput());
        self::assertSame('', $run->getOutput(), 'Nothing for the workflow to go on with.');

        return $run->getErrorOutput();
    }

    private function check(?string $directory = null): Process
    {
        $run = new Process([\dirname(__DIR__, 2).'/.github/release-pins.sh', $directory ?? $this->root]);
        $run->run();

        return $run;
    }
}
