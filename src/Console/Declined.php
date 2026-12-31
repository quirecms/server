<?php

declare(strict_types=1);

namespace Quire\Server\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A question whose answer was no: what that means is said. With "--no-interaction" nobody was asked,
 * so what was asked for wasn't done: a failure, for a script that goes by the exit code.
 */
final class Declined
{
    public static function say(SymfonyStyle $io, InputInterface $input): int
    {
        if ($input->isInteractive()) {
            $io->writeln('Nothing changed.');

            return Command::SUCCESS;
        }

        $io->error('Nothing changed: it asks first, and --no-interaction leaves nobody to answer. "--yes" goes ahead without asking.');

        return Command::FAILURE;
    }
}
