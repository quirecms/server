<?php

declare(strict_types=1);

namespace Quire\Server\Tests\ServerUpdate;

use Quire\Server\Process\ProcessResult;
use Quire\Server\Tests\ScriptedRunner;

/**
 * Docker as ServerSwap asks it, scripted: the server's updater containers that run, as Docker lists
 * them (by ID only), and each one's image as it was made with (docker inspect).
 */
final class UpdaterContainers
{
    /**
     * @return array<string, \Closure(list<string>, ?string, ?string): ProcessResult>
     */
    public static function running(string ...$images): array
    {
        $images = array_values($images);
        $ids = [];

        foreach (array_keys($images) as $i) {
            $ids[] = \sprintf('c%011d', $i);
        }

        return [
            'docker ps' => static fn (): ProcessResult => ScriptedRunner::ok(['docker', 'ps'], implode('', array_map(static fn (string $id): string => $id."\n", $ids))),
            'docker inspect' => static function (array $command) use ($ids, $images): ProcessResult {
                \assert(\array_slice($command, -\count($ids)) === $ids, 'Each one listed is inspected.');

                return ScriptedRunner::ok(['docker', 'inspect'], implode('', array_map(static fn (string $image): string => $image."\n", $images)));
            },
        ];
    }
}
