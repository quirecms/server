<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Release;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Whether a release's image is an index of exactly its platforms (.github/release-platforms.sh), read from
 * the registry's own answer: a server on another processor must have its update stop where it gets the
 * image, and only an index without its platform makes that happen. The fixture is 0.8.0's real index.
 */
final class ReleasePlatformsTest extends TestCase
{
    public function testTheIndexOfItsPlatformsAndAttestationsIsAccepted(): void
    {
        $run = $this->check('linux/amd64,linux/arm64', $this->index());

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("The image is an index of linux/amd64 linux/arm64 and its attestations.\n", $run->getOutput());
        self::assertSame(0, $this->check('linux/arm64,linux/amd64', $this->index())->getExitCode(), 'In any order.');
    }

    public function testAnIndexWithAPlatformTheReleaseIsntForIsRefused(): void
    {
        $run = $this->check('linux/amd64', $this->index());

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('The image is for linux/amd64 linux/arm64 but the release is for linux/amd64', $run->getErrorOutput());
    }

    public function testAnIndexWithoutAPlatformTheReleaseIsForIsRefused(): void
    {
        $index = $this->index();
        $index['manifests'] = array_values(array_filter($index['manifests'], static fn (array $m): bool => 'arm64' !== ($m['platform']['architecture'] ?? null)));

        $run = $this->check('linux/amd64,linux/arm64', $index);

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('The image is for linux/amd64 but the release is for linux/amd64 linux/arm64', $run->getErrorOutput());
        self::assertSame(0, $this->check('linux/amd64', $index)->getExitCode(), 'An x86_64 release: its attestations aside, x86_64 alone.');
    }

    public function testAPlainImageIsRefused(): void
    {
        // What a single-platform push is without attestations: a server on another processor pulls it
        $manifest = ['schemaVersion' => 2, 'mediaType' => 'application/vnd.oci.image.manifest.v1+json', 'config' => ['mediaType' => 'application/vnd.oci.image.config.v1+json', 'digest' => 'sha256:'.str_repeat('a', 64), 'size' => 1], 'layers' => []];

        $run = $this->check('linux/amd64', $manifest);

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('The image isn\'t an index of platforms (application/vnd.oci.image.manifest.v1+json)', $run->getErrorOutput());
    }

    public function testAPlatformTwiceIsRefused(): void
    {
        $index = $this->index();
        $index['manifests'][] = $index['manifests'][0];

        $run = $this->check('linux/amd64,linux/arm64', $index);

        self::assertSame(1, $run->getExitCode());
        self::assertStringContainsString('The image names a platform twice: linux/amd64', $run->getErrorOutput());
    }

    public function testArm64sDefaultVariantIsLeftUnsaid(): void
    {
        $index = $this->index();
        foreach ($index['manifests'] as $i => $m) {
            if ('arm64' === ($m['platform']['architecture'] ?? null)) {
                $index['manifests'][$i]['platform']['variant'] = 'v8';
            }
        }

        self::assertSame(0, $this->check('linux/amd64,linux/arm64', $index)->getExitCode());
    }

    public function testAnswersThatArentAnIndexAreRefused(): void
    {
        self::assertSame(1, $this->check('linux/amd64', 'not json')->getExitCode());
        self::assertSame(1, $this->check('linux/amd64', '')->getExitCode());
        self::assertSame(1, $this->check('', $this->index())->getExitCode(), 'No platforms given.');
    }

    /**
     * @return array{mediaType: string, manifests: list<array{platform: array<string, string>}>}
     */
    private function index(): array
    {
        /** @var array{mediaType: string, manifests: list<array{platform: array<string, string>}>} $index */
        $index = json_decode((string) file_get_contents(__DIR__.'/Fixtures/server-0.8.0-index.json'), true, flags: \JSON_THROW_ON_ERROR);

        return $index;
    }

    /**
     * @param array<mixed>|string $answer
     */
    private function check(string $platforms, array|string $answer): Process
    {
        $process = new Process(['sh', \dirname(__DIR__, 2).'/.github/release-platforms.sh', $platforms]);
        $process->setInput(\is_string($answer) ? $answer : json_encode($answer, \JSON_THROW_ON_ERROR));
        $process->run();

        return $process;
    }
}
