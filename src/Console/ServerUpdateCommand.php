<?php

declare(strict_types=1);

namespace Quire\Server\Console;

use Quire\Server\Registry\UpdatePolicies;
use Quire\Server\Release\ReleaseVerificationFailed;
use Quire\Server\Release\Version;
use Quire\Server\ServerUpdate\ServerBackup;
use Quire\Server\ServerUpdate\ServerUpdateFailed;
use Quire\Server\ServerUpdate\ServerUpdater;
use Quire\Server\Site\SiteName;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'server:update',
    description: 'Update the server itself to a newer release (or undo its last update)',
    help: <<<'HELP'
        Gets the release and checks it as the installer does (its signature, by Quire Server's release
        workflow; its files' checksum; its image by digest), then: waits for what is being done to sites to
        finish (a minute at most), backs the server up (its files, settings and database), replaces it and checks each
        part is healthy. If anything fails, the server is put back as it was by itself. Sites keep
        running; they're offline only for the seconds the front door is replaced, when it changes.

          <info>quire-server update</info>                   the latest release
          <info>quire-server update --to=0.2.0</info>   that release
          <info>quire-server update --check</info>           only say whether there's a newer one
          <info>quire-server update --undo</info>            back to the release before the last update (within a week)
        HELP,
)]
final readonly class ServerUpdateCommand
{
    public function __construct(
        private ServerUpdater $updater,
        private bool $inUpdater,
        private UpdatePolicies $policies,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Option(description: 'The release to update to, e.g. "0.2.0" (the latest when not given)')]
        ?string $to = null,
        #[Option(description: 'Only say whether there\'s a newer release')]
        bool $check = false,
        #[Option(description: 'Go back to the release before the last update')]
        bool $undo = false,
        #[Option(description: 'Don\'t ask')]
        bool $yes = false,
    ): int {
        if (!$this->inUpdater) {
            $io->error('The server updates itself from its updater: run "quire-server update" on the machine.');

            return Command::FAILURE;
        }

        try {
            $asked = null === $to ? null : new Version($to);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        if ($undo) {
            return $this->undo($io, $input, $yes);
        }

        $cut = $this->updater->cutShort();

        if (null !== $cut) {
            $io->error(\sprintf('The update from %s to %s was cut short (the machine stopped in the middle): the server may run neither. "quire-server update --undo" puts it back as it was; then update again.', $cut['from'], $cut['to']));

            return Command::FAILURE;
        }

        $running = $this->updater->running();

        try {
            $target = $this->updater->target($asked);
        } catch (\DomainException|ReleaseVerificationFailed $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        if (!$target instanceof Version) {
            $io->success(\sprintf('Quire Server %s runs: it\'s the latest release.', $running));

            return Command::SUCCESS;
        }

        $from = $running instanceof Version ? 'Quire Server '.$running : 'a build from a checkout';

        if ($check) {
            $io->writeln(\sprintf('Quire Server %s is available (this server runs %s): "quire-server update" installs it.', $target, $from));

            return Command::SUCCESS;
        }

        $io->title(\sprintf('Updating from %s to Quire Server %s', $from, $target));

        if (!$yes && !$io->confirm('Update now? Sites keep running.', true)) {
            return Declined::say($io, $input);
        }

        try {
            $this->updater->update($target, Requester::CHANNEL, Requester::name(), static fn (string $line) => $io->writeln('  '.$line));
        } catch (ServerUpdateFailed $e) {
            return $this->failed($io, 'The update failed', $e);
        }

        $io->success(\sprintf('Quire Server %s runs. "quire-server update --undo" goes back, within a week.', $target));

        return Command::SUCCESS;
    }

    private function undo(SymfonyStyle $io, InputInterface $input, bool $yes): int
    {
        $backup = $this->updater->undoable();

        if (!$backup instanceof ServerBackup) {
            $io->error('There\'s no update to undo (only the last one can be, for a week).');

            return Command::FAILURE;
        }

        if ($this->updater->databaseChangedSince($backup)) {
            $io->error('PostgreSQL was upgraded (or the upgrade undone) after the last update: the update can\'t be undone any more.');

            return Command::FAILURE;
        }

        $io->title(\sprintf('Undoing the update from %s to %s of %s', $backup->from, $backup->to, $backup->createdAt->format('Y-m-d H:i')));

        if ($this->updater->undoRestoresDatabase($backup)) {
            $io->warning('That update changed the server\'s database: its backup from before is restored, and what changed in it since (sites added or removed, the operations\' record) is lost.');
        }

        try {
            $settings = $this->updater->settingsUndone($backup);

            if ([] !== $settings) {
                $io->warning([
                    'The server\'s settings go back as they were before the update. These change:',
                    ...array_map(static fn (string $name, array $values): string => \sprintf('%s: %s → %s', $name, $values['now'], $values['then']), array_keys($settings), $settings),
                    ServerUpdater::before06($backup)
                        ? \sprintf('The machine\'s update hour and restart follow them (%s doesn\'t set them). Set again what you keep once it runs 0.6 again ("quire-server settings:set").', $backup->from)
                        : 'Set again what you keep ("quire-server settings:set").',
                ]);
            }
        } catch (\Throwable $e) {
            $io->warning(\sprintf('Which settings change couldn\'t be told (%s): the server\'s settings go back as they were before the update, whatever was set since.', $e->getMessage()));
        }

        if (!$yes && !$io->confirm('Undo it now? Sites keep running.', false)) {
            return Declined::say($io, $input);
        }

        // 0.5 doesn't hold third-party packages where they are: their sites' automatic updates go off.
        $held = $this->holdThirdParty($io, $backup);

        try {
            $machine = $this->updater->undo($backup, Requester::CHANNEL, Requester::name(), static fn (string $line) => $io->writeln('  '.$line));
        } catch (ServerUpdateFailed $e) {
            if ($e->restored) {
                foreach ($held as $site => $policy) {
                    $this->policies->set(new SiteName($site), $policy);
                }
            }

            return $this->failed($io, 'Undoing the update failed', $e);
        }

        $io->success(\sprintf('It runs as before the update (%s).', $backup->from));

        if (null !== $machine) {
            $io->warning($machine);
        }

        if ([] !== $held) {
            $io->warning([
                \sprintf('The automatic updates of %s are off now: %s doesn\'t hold third-party packages where they are, and would move them unreviewed. Don\'t update them by hand either until the server runs 0.6 again.', implode(', ', array_keys($held)), $backup->from),
                'Once it does, turn them on again: '.implode('; ', array_map(static fn (string $site, string $policy): string => \sprintf('quire-server site:updates %s %s', $site, $policy), array_keys($held), $held)),
            ]);
        }

        return Command::SUCCESS;
    }

    /**
     * Turns off the automatic updates of every managed site with third-party packages, when the undo
     * goes back before 0.6 (which holds them).
     *
     * @return array<string, string> Site => its policy before
     */
    private function holdThirdParty(SymfonyStyle $io, ServerBackup $backup): array
    {
        if (!ServerUpdater::before06($backup)) {
            return [];
        }

        try {
            $sites = $this->updater->thirdPartySites();
        } catch (\Throwable $e) {
            $io->warning(\sprintf('Which sites have third-party packages couldn\'t be told (%s): %s doesn\'t hold them where they are. Turn off the automatic updates of any site you added one to ("quire-server site:updates <site> off").', $e->getMessage(), $backup->from));

            return [];
        }

        $held = [];

        foreach (array_keys($sites) as $site) {
            $name = new SiteName($site);
            $policy = $this->policies->of($name);

            if (UpdatePolicies::OFF !== $policy) {
                $this->policies->set($name, UpdatePolicies::OFF);
                $held[$site] = $policy;
            }
        }

        return $held;
    }

    private function failed(SymfonyStyle $io, string $what, ServerUpdateFailed $e): int
    {
        $io->error($e->restored
            ? [$what.' and changed nothing: the server runs as it was.', $e->getMessage()]
            : [$what.', and so did putting the server back: it needs you.', $e->getMessage(), 'Its backup: '.$e->backup, 'The log: quire-server operations']);

        return Command::FAILURE;
    }
}
