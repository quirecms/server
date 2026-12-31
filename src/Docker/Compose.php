<?php

declare(strict_types=1);

namespace Quire\Server\Docker;

use Quire\Server\Process\Failures;
use Quire\Server\Process\ProcessResult;
use Quire\Server\Process\ProcessRunner;
use Quire\Server\Registry\RuntimeBuilds;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Docker Compose for sites, each on its own socket of the Docker gate (Gate), which holds what Docker
 * receives to what the site is allowed. Building and starting always check the site's whole
 * configuration against the policy first: there's no way to start a site without it. Building checks
 * Quire's runtime images it's built on too (RuntimeImages), and builds on the site's own rootless
 * BuildKit (Builders).
 */
final readonly class Compose
{
    public function __construct(
        private ProcessRunner $runner,
        private ComposePolicy $policy,
        private ComposeFiles $files,
        private RuntimeImages $runtime,
        private RuntimeBuilds $builds,
        private Gate $gate,
        private Builders $builders,
        /** The code it builds against Quire's signed feed */
        private ?\Quire\Server\Update\CodeCheck $code = null,
        /** How long a build waits before trying again, after a download failed on the way */
        private float $retrySeconds = 30.0,
    ) {
    }

    /**
     * The site's configuration, all files merged, as the policy reads it.
     *
     * @return array<mixed>
     */
    public function config(SiteProject $project): array
    {
        $result = $this->compose($project, ['config', '--format', 'json', '--no-env-resolution'], timeout: 60)->orFail('Reading the Compose configuration');

        try {
            $config = json_decode($result->output, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Docker Compose printed a configuration that isn\'t JSON.', $e->getCode(), previous: $e);
        }

        if (!\is_array($config)) {
            throw new \RuntimeException('Docker Compose printed a configuration that isn\'t an object.');
        }

        return $config;
    }

    /**
     * @throws PolicyViolation When the configuration isn't allowed
     */
    public function check(SiteProject $project): void
    {
        $this->checked($project);
    }

    /**
     * @return array<mixed> The configuration that passed
     */
    private function checked(SiteProject $project): array
    {
        // Before Compose reads anything: it would read the files they name.
        $violations = $this->files->violations($project);

        if ([] !== $violations) {
            throw new PolicyViolation($project->name(), $violations);
        }

        $config = $this->config($project);
        $violations = $this->policy->violations($config, $project->policy);

        if ([] !== $violations) {
            throw new PolicyViolation($project->name(), $violations);
        }

        return $config;
    }

    /**
     * The Dockerfiles the site's builds use, as paths in its folder (its merged configuration's).
     *
     * @param array<mixed> $config
     *
     * @return list<string>
     */
    private function dockerfiles(array $config, string $directory): array
    {
        $files = [];

        foreach (\is_array($config['services'] ?? null) ? $config['services'] : [] as $service) {
            $build = \is_array($service) && \is_array($service['build'] ?? null) ? $service['build'] : null;

            if (null === $build) {
                continue;
            }

            $context = \is_string($build['context'] ?? null) ? rtrim($build['context'], '/') : $directory;
            $relative = $context === $directory ? '' : (str_starts_with($context, $directory.'/') ? substr($context, \strlen($directory) + 1).'/' : null);
            $file = \is_string($build['dockerfile'] ?? null) ? $build['dockerfile'] : 'Dockerfile';

            if (null !== $relative) {
                $files[] = str_starts_with($file, '/') ? ltrim(substr($file, \strlen($directory)), '/') : $relative.$file;
            }
        }

        return [] === $files ? ['Dockerfile'] : array_values(array_unique($files));
    }

    /**
     * @param (\Closure(string): void)|null $output
     */
    public function build(SiteProject $project, ?\Closure $output = null): void
    {
        $config = $this->checked($project);
        $say = $output ?? static function (string $line): void {};

        // Quire's packages as Quire released them, or nothing is built (CodeNotReleased)
        if ($this->code instanceof \Quire\Server\Update\CodeCheck) {
            $lock = $project->directory.'/composer.lock';

            foreach (is_file($lock) ? $this->code->lock($lock) : ['No composer.lock: the quire/* packages its build resolves aren\'t checked against Quire\'s release feed.'] as $note) {
                $say('Note: '.$note."\n");
            }
        }
        // On Quire's runtime images by the digests checked (the command line's arguments win over the site's)
        $arguments = [];
        $pinned = $this->runtime->pinned($project->directory, static fn (string $line) => $say($line."\n"), $this->dockerfiles($config, rtrim($project->directory, '/')));

        foreach ($pinned as $name => $image) {
            $arguments[] = '--build-arg';
            $arguments[] = $name.'='.$image;
        }

        $site = $this->gate->site($project);
        $builder = $this->builders->ensure($project, $site, $output);

        try {
            $built = $this->compose($project, ['build', '--pull', '--builder', $builder, ...$arguments], timeout: 1800, output: $output);

            $said = $built->output."\n".$built->errorOutput;

            // A download that failed on the way (a host's 504, a connection cut, a host that's gone for a
            // moment, one package refused) passes by itself: once more, whatever the second one fails with
            if (!$built->successful() && (Failures::transient($said) || Failures::unreachable($said) || Failures::refusedDownload($said))) {
                $say(\sprintf("A download failed on the way (%s). Trying again in %d s…\n", Failures::explain($said)['why'] ?? 'a host didn\'t answer', (int) $this->retrySeconds));
                usleep((int) ($this->retrySeconds * 1_000_000));
                $built = $this->compose($project, ['build', '--pull', '--builder', $builder, ...$arguments], timeout: 1800, output: $output);
            }
        } finally {
            // Its builder runs only while it builds (Builders)
            foreach ($this->builders->release($project, $site) as $note) {
                $say('Note: '.$note."\n");
            }
        }

        $built->orFail('Building the site');
        // What it's built on now: a newer runtime is built on at night.
        $this->builds->record($project->name(), $pinned);
    }

    /**
     * Starts the site and waits until its containers are healthy.
     *
     * @param (\Closure(string): void)|null $output
     */
    /**
     * @param list<string> $services Only these (none: all of them), e.g. a copy's web container before its workers
     */
    public function up(SiteProject $project, ?\Closure $output = null, array $services = []): void
    {
        $this->check($project);
        // Its own network moves to its addresses (a site of a release before 0.4.0, or adopted): Compose
        // makes the network again, but reconnects the containers it doesn't make again without their
        // service's name (Compose 5.6), so "database" wouldn't resolve. All are made again.
        // And containers made before the gate wrote what Docker would otherwise decide (YorvoGate 0.3:
        // Docker's built-in seccomp profile, a private cgroup namespace): made again, they carry them.
        $unhardened = $this->madeBeforeTheGateHardened($project);

        if (null === $unhardened && $output instanceof \Closure) {
            $output("Note: whether the site's containers carry the gate's seccomp profile couldn't be read from Docker: they're made again only if their configuration changed.\n");
        }

        $recreate = $this->moves($project) || true === $unhardened ? ['--force-recreate'] : [];
        $this->compose($project, ['up', '--detach', '--wait', '--wait-timeout', '600', '--remove-orphans', '--no-build', ...$recreate, ...$services], timeout: 900, output: $output)->orFail('Starting the site');
    }

    /**
     * Whether a container of the site was made before the gate set its seccomp profile ("seccomp=builtin",
     * which YorvoGate 0.3 writes into every site container it creates that doesn't set one); null when
     * Docker couldn't say.
     */
    private function madeBeforeTheGateHardened(SiteProject $project): ?bool
    {
        $listed = $this->runner->run(['docker', 'container', 'ls', '--all', '--quiet', '--no-trunc', '--filter', 'label='.Gate::OWNER_LABEL.'='.$project->name()], $this->gate->trusted(), timeout: 60);

        if (!$listed->successful()) {
            return null;
        }

        $ids = array_values(array_filter(explode("\n", trim($listed->output)), static fn (string $id): bool => '' !== $id));

        if ([] === $ids) {
            return false;
        }

        $inspected = $this->runner->run(['docker', 'container', 'inspect', '--format', '{{json .HostConfig.SecurityOpt}}', ...$ids], $this->gate->trusted(), timeout: 60);

        if (!$inspected->successful()) {
            return null;
        }

        foreach (explode("\n", trim($inspected->output)) as $line) {
            $options = json_decode($line, true);

            if (!\is_array($options) || !\in_array('seccomp=builtin', $options, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the site's own network is there at other addresses than the ones the server planned.
     */
    private function moves(SiteProject $project): bool
    {
        $subnet = $project->policy->subnet;

        if (!$subnet instanceof \Quire\Server\Network\Ipv4Cidr) {
            return false;
        }

        $network = $this->runner->run(['docker', 'network', 'inspect', '--format', '{{range .IPAM.Config}}{{.Subnet}} {{end}}', $project->name().'_default'], $this->gate->trusted(), timeout: 60);

        return $network->successful() && [(string) $subnet] !== array_values(array_filter(explode(' ', trim($network->output)), static fn (string $part): bool => '' !== $part));
    }

    /**
     * Starts a site with the configuration it had before the server changed it, unchecked, on the
     * gate's trusted socket: only to put back exactly what was running before (e.g. when adopting it
     * failed), never anything new. A site installed before the server publishes its own ports, which a
     * site's socket refuses. Its env file must be the copy the server kept of the one it had.
     *
     * @param (\Closure(string): void)|null $output
     */
    public function restoreAsBefore(SiteProject $project, string $envFileBefore, ?\Closure $output = null): void
    {
        $before = new SiteProject($project->directory, $envFileBefore, $project->policy);
        $this->compose($before, ['up', '--detach', '--wait', '--wait-timeout', '300', '--remove-orphans', '--no-build'], timeout: 600, output: $output, trusted: true)->orFail('Starting the site as it was');
    }

    /**
     * Stops some of the site's services and leaves their containers, for "up" to start again; a service
     * the site doesn't have is left out.
     *
     * @param list<string>                  $services
     * @param (\Closure(string): void)|null $output
     */
    public function stop(SiteProject $project, array $services, ?\Closure $output = null): void
    {
        $has = $this->config($project)['services'] ?? [];
        $services = array_values(array_filter($services, static fn (string $service): bool => \is_array($has) && \array_key_exists($service, $has)));

        if ([] === $services) {
            return;
        }

        $this->compose($project, ['stop', ...$services], timeout: 300, output: $output)->orFail('Stopping '.implode(', ', $services));
    }

    /**
     * @param (\Closure(string): void)|null $output
     */
    public function down(SiteProject $project, bool $volumes, ?\Closure $output = null): void
    {
        $this->compose($project, ['down', '--remove-orphans', ...($volumes ? ['--volumes'] : [])], timeout: 300, output: $output)->orFail('Stopping the site');
    }

    /**
     * Removes the site's builder and its build cache, and its scope on the gate: with the site.
     */
    public function forget(string $project): void
    {
        $this->builders->remove($project);
        $this->gate->remove($project);
    }

    /**
     * Runs a command in one of the site's running containers.
     *
     * @param list<string>                  $command
     * @param (\Closure(string): void)|null $output
     */
    public function exec(SiteProject $project, string $service, array $command, ?\Closure $output = null, float $timeout = 600, ?string $inputFile = null): ProcessResult
    {
        return $this->compose($project, ['exec', '-T', $service, ...$command], timeout: $timeout, output: $output, inputFile: $inputFile);
    }

    /**
     * Runs a command in a container of its own, made for it from one of the site's services (its image,
     * user, volumes, networks and limits) and removed after: for work the service's running containers
     * must not be up for, e.g. a restore. The configuration is checked first, as for "up". It gets none
     * of the service's network aliases (no "--use-aliases"): the front door can't find it, and no
     * visitor reaches it. Nothing else of the site is started for it ("--no-deps"). Its name is fixed
     * (oneOff()): Docker gives a container its name as an alias on every network it joins, and the gate
     * allows a site only the names its scope lists on the server's shared networks (Gate::scope). One
     * left by a run cut short is removed first, so a site runs one at a time: call it only under the
     * site's lock (SiteLock), or the removal stops another caller's run.
     *
     * @param list<string>                  $command
     * @param array<string, string>         $env     Set in the container, beside the service's own
     * @param (\Closure(string): void)|null $output
     */
    public function run(SiteProject $project, string $service, array $command, array $env = [], ?\Closure $output = null, float $timeout = 600, ?string $inputFile = null): ProcessResult
    {
        $this->check($project);
        $variables = [];

        foreach ($env as $name => $value) {
            if (1 !== preg_match('/^[A-Z_][A-Z0-9_]*\z/', $name)) {
                throw new \InvalidArgumentException(\sprintf('"%s" isn\'t a variable\'s name.', $name));
            }

            $variables[] = '-e';
            $variables[] = $name.'='.$value;
        }

        $name = self::oneOff($project->name(), $service);
        $this->runner->run(['docker', 'container', 'rm', '--force', $name], $this->gate->site($project), timeout: 120);

        return $this->compose($project, ['run', '--rm', '--no-deps', '-T', '--name', $name, ...$variables, $service, ...$command], timeout: $timeout, output: $output, inputFile: $inputFile);
    }

    /**
     * The name of a service's one-off container (run()), e.g. "jane-php-oneoff": inside the site's
     * prefix, and no name Compose gives its service's own containers ("jane-php-1").
     */
    public static function oneOff(string $project, string $service): string
    {
        return $project.'-'.$service.'-oneoff';
    }

    /**
     * Copies a file out of one of the site's containers: a plain file only. Docker copies a link as a
     * link, and the site makes its own files: one pointing at "/srv/quire/sites/<other>/prod.env" would
     * then be the agent's to read, as root, wherever this copy is used (a backup is streamed back into
     * a site). So a link is followed inside the container, among its own files, and anything but a
     * plain file is refused.
     */
    public function copyFrom(SiteProject $project, string $service, string $source, string $destination): void
    {
        $filesystem = new Filesystem();
        $folder = \dirname($destination).'/.copy-'.bin2hex(random_bytes(6));
        $copy = $folder.'/'.basename($destination);
        $filesystem->mkdir($folder, 0o700);

        try {
            $this->compose($project, ['cp', '--follow-link', $service.':'.$source, $copy], timeout: 3600)->orFail('Copying out of the site');

            if (is_link($copy) || !is_file($copy)) {
                throw new \RuntimeException(\sprintf('"%s" in the site isn\'t a plain file: not copied out of it.', $source));
            }

            $filesystem->rename($copy, $destination, true);
        } finally {
            $filesystem->remove($folder);
        }
    }

    /**
     * The image a service of the site runs (e.g. "jane-php-prod"), as its configuration names it.
     */
    public function image(SiteProject $project, string $service): string
    {
        $config = $this->config($project);
        $services = \is_array($config['services'] ?? null) ? $config['services'] : [];
        $image = \is_array($services[$service] ?? null) ? ($services[$service]['image'] ?? null) : null;

        return \is_string($image) && '' !== $image ? $image : throw new \RuntimeException(\sprintf('The site\'s "%s" service names no image.', $service));
    }

    /**
     * The state of each of the site's containers.
     *
     * @return list<array{service: string, state: string, health: string}>
     */
    public function ps(SiteProject $project): array
    {
        $result = $this->compose($project, ['ps', '--all', '--format', 'json'], timeout: 60);

        if (!$result->successful()) {
            return [];
        }

        $containers = [];

        // One JSON object per line.
        foreach (explode("\n", trim($result->output)) as $line) {
            $container = '' === $line ? null : json_decode($line, true);

            if (\is_array($container)) {
                $containers[] = [
                    'service' => \is_string($container['Service'] ?? null) ? $container['Service'] : '',
                    'state' => \is_string($container['State'] ?? null) ? $container['State'] : '',
                    'health' => \is_string($container['Health'] ?? null) ? $container['Health'] : '',
                ];
            }
        }

        return $containers;
    }

    /**
     * @param list<string>                  $arguments
     * @param (\Closure(string): void)|null $output
     */
    private function compose(SiteProject $project, array $arguments, float $timeout, ?\Closure $output = null, ?string $inputFile = null, bool $trusted = false): ProcessResult
    {
        return $this->runner->run(
            ['docker', 'compose', '--project-directory', $project->directory, '--env-file', $project->envFile, '--project-name', $project->name(), ...$arguments],
            [
                ...($trusted ? $this->gate->trusted() : $this->gate->site($project)),
                'COMPOSE_ANSI' => 'never',
                'COMPOSE_PROGRESS' => 'plain',
                // Only the env file says which files and project: nothing inherited.
                'COMPOSE_FILE' => false,
                'COMPOSE_PROJECT_NAME' => false,
                'COMPOSE_PROFILES' => false,
                'COMPOSE_ENV_FILES' => false,
            ],
            $project->directory,
            $timeout,
            $output,
            inputFile: $inputFile,
        );
    }
}
