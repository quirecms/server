<?php

declare(strict_types=1);

namespace Quire\Server\Docker;

use Quire\Server\Network\Ipv4Cidr;

/**
 * The agent's gate before it builds or starts a site: the site's whole Compose configuration, as
 * "docker compose config --format json --no-env-resolution" resolves it (every file merged, paths
 * absolute), checked against what a site may do on a shared server.
 *
 * Access to the Docker API is root on the machine: whoever can create containers can create one
 * that mounts the host or runs privileged. Docker's own authorization plugins have been bypassed
 * (CVE-2024-41110, CVE-2026-34040), so this check is the boundary, and it fails closed: a setting
 * it doesn't know is refused until it has been reviewed, since new Compose versions keep adding
 * settings with host powers (e.g. "use_api_socket", which hands a container the Docker socket, or
 * "provider", which runs a program where Compose runs).
 *
 * A site may: build from its own folder, run containers from any image, use its own volumes and
 * networks, and join the server's shared networks only as its context allows (its domains as aliases
 * on the front door's network, nothing on the database's). It may not: run privileged or with extra
 * capabilities, share the host's namespaces, publish ports, mount host paths or other projects'
 * volumes, read files outside its folder, or take names that belong to others.
 */
final readonly class ComposePolicy
{
    /**
     * Service settings without host powers: allowed as they are. Among them, some that look as if they
     * reached beyond the container but don't: "dns", "dns_opt", "dns_search" and "extra_hosts" only
     * change what the container itself resolves (it reaches the same addresses through its networks'
     * gateway anyway), "labels" are data (but the
     * server's and Docker's own: refused below). Limits ("shm_size", "tmpfs", memory) are charged to
     * the container's own memory limit, which every service must have.
     */
    private const array SAFE_SERVICE_KEYS = [
        'attach', 'cap_drop', 'command', 'cpu_count', 'cpu_percent', 'cpu_period', 'cpu_quota', 'cpu_rt_period', 'cpu_rt_runtime', 'cpu_shares', 'cpus', 'cpuset',
        'depends_on', 'develop', 'dns', 'dns_opt', 'dns_search', 'entrypoint', 'environment', 'expose', 'extra_hosts', 'healthcheck', 'image', 'init',
        'labels', 'mac_address', 'mem_limit', 'mem_reservation', 'mem_swappiness', 'memswap_limit', 'pids_limit', 'platform', 'profiles', 'pull_policy', 'read_only', 'restart',
        'scale', 'shm_size', 'stdin_open', 'stop_signal', 'tmpfs', 'tty', 'ulimits', 'user', 'working_dir', 'secrets', 'configs',
    ];

    /**
     * Service settings that are allowed only with the values checked below. "cgroup" is a namespace
     * ("host" shares the host's control groups); "logging" only with the json-file, local and none
     * drivers (the others write to the host or to the network: syslog, journald, fluentd, gelf…).
     */
    private const array CHECKED_SERVICE_KEYS = [
        'annotations', 'build', 'blkio_config', 'cap_add', 'cgroup', 'deploy', 'env_file', 'ipc', 'isolation', 'label_file', 'logging', 'network_mode', 'networks', 'oom_kill_disable', 'oom_score_adj',
        'pid', 'ports', 'post_start', 'pre_stop', 'runtime', 'security_opt', 'stop_grace_period', 'userns_mode', 'uts', 'volumes',
    ];

    /**
     * Capabilities a service may add back after dropping them all, each among Docker's defaults and with
     * no power over the host: binding ports below 1024 inside its own network namespace (FrankenPHP's
     * binary carries it as a file capability, and can't even start without it under
     * "no-new-privileges"), and what a database's entrypoint needs to own its data and become its user
     * (CHOWN, DAC_OVERRIDE, FOWNER, SETGID, SETUID). Never NET_RAW or NET_ADMIN (spoofing and
     * reconfiguring the networks other sites are on), nor any SYS_ one.
     */
    public const array ALLOWED_CAPABILITIES = ['NET_BIND_SERVICE', 'CHOWN', 'DAC_OVERRIDE', 'FOWNER', 'SETGID', 'SETUID'];

    /**
     * A service's name: no dash. Docker names its container "<project>-<service>-1", and a site's name
     * may have dashes: site "jane" with a service "blog-php" would take "jane-blog-php-1", the container
     * of site "jane-blog"'s "php", and one of the two sites couldn't start.
     */
    private const string SERVICE_NAME = '/^[a-z0-9][a-z0-9_]{0,62}\z/';

    /** The most processes a container may run (the Docker gate's max_pids, gate/yorvogate.yaml) */
    public const int MAX_PIDS = 4096;

    /** The most memory a container may have: 64 GiB (the gate's max_memory) */
    public const int MAX_MEMORY = 64 << 30;

    /**
     * The limits a service may set ("ulimits"), the gate's too: no real-time priority ("rtprio"),
     * locked memory or niceness above the others' on a shared machine.
     */
    public const array ULIMITS = ['nofile', 'nproc', 'core', 'stack'];

    /**
     * The longest a service may take to stop ("stop_grace_period"): 2 minutes. The server stops a
     * site's services for its updates and restores, and waits for them (5 minutes at most): a site
     * can't hold one of them up for longer than this.
     */
    public const int MAX_STOP_GRACE_SECONDS = 120;

    /** Service settings no site may use */
    private const array FORBIDDEN_SERVICE_KEYS = [
        'cgroup_parent' => 'places the container in another control group',
        'container_name' => 'takes a fixed container name, which may belong to another project',
        'credential_spec' => 'uses host credentials',
        'device_cgroup_rules' => 'gives access to host devices',
        'devices' => 'gives access to host devices',
        'domainname' => 'sets the domain the container names itself by: Docker names a site\'s containers',
        'external_links' => 'links to containers of other projects',
        'gpus' => 'gives access to host GPUs',
        'hostname' => 'sets the name the container gives itself: Docker names a site\'s containers, by their service',
        'links' => 'adds legacy links (use networks)',
        'models' => 'runs AI models through the host',
        'privileged' => 'runs privileged, with full access to the host',
        'provider' => 'runs a program where Compose runs',
        'storage_opt' => 'changes the host\'s storage driver options',
        'sysctls' => 'changes kernel parameters',
        'use_api_socket' => 'hands the container the Docker socket',
        'volumes_from' => 'mounts the volumes of other containers',
    ];

    private const array TOP_LEVEL_KEYS = ['name', 'services', 'volumes', 'networks', 'secrets', 'configs'];

    /**
     * The settings allowed below a service's, level by level: fail-closed there too, as a new setting
     * with host powers may come at any level (a build's, a mount's, a network's IPAM). Some are
     * checked further below; the rest have no power over the host or other sites.
     */
    private const array NESTED_KEYS = [
        'build' => ['context', 'dockerfile', 'dockerfile_inline', 'args', 'labels', 'target', 'tags', 'no_cache', 'pull', 'shm_size', 'extra_hosts', 'ulimits', 'platforms', 'provenance', 'sbom',
            // Checked in build()
            'network', 'isolation', 'additional_contexts', 'ssh', 'secrets', 'entitlements', 'cache_to', 'cache_from', 'privileged'],
        'deploy' => ['mode', 'replicas', 'labels', 'resources', 'restart_policy', 'update_config', 'rollback_config', 'placement', 'endpoint_mode'],
        'deploy.resources' => ['limits', 'reservations'],
        'deploy.resources.limits' => ['cpus', 'memory', 'pids'],
        'deploy.resources.reservations' => ['cpus', 'memory', 'devices'],
        'mount' => ['type', 'source', 'target', 'read_only', 'consistency', 'volume', 'tmpfs'],
        'mount.volume' => ['nocopy', 'subpath'],
        'mount.tmpfs' => ['size', 'mode'],
        'logging' => ['driver', 'options'],
        'blkio_config' => ['weight', 'weight_device', 'device_read_bps', 'device_write_bps', 'device_read_iops', 'device_write_iops'],
        'hook' => ['command', 'user', 'privileged', 'working_dir', 'environment'],
        'attachment' => ['aliases', 'ipv4_address', 'ipv6_address', 'link_local_ips', 'mac_address', 'driver_opts', 'priority', 'gw_priority', 'interface_name'],
        'reference' => ['source', 'target', 'uid', 'gid', 'mode'],
        'volume' => ['name', 'driver', 'driver_opts', 'external', 'labels'],
        'network' => ['name', 'driver', 'driver_opts', 'external', 'labels', 'ipam', 'internal', 'attachable', 'enable_ipv4', 'enable_ipv6'],
        'network.ipam' => ['driver', 'config', 'options'],
        'network.ipam.config' => ['subnet', 'ip_range', 'gateway', 'aux_addresses'],
        'secret' => ['name', 'file', 'environment', 'content', 'external', 'labels'],
    ];

    /**
     * @param array<mixed> $config What "docker compose config --format json --no-env-resolution" printed, decoded
     *
     * @return list<string> What's not allowed, each saying where; empty when the configuration passes
     */
    public function violations(array $config, PolicyContext $context): array
    {
        $violations = [];

        foreach (array_keys($config) as $key) {
            if (\is_string($key) && !\in_array($key, self::TOP_LEVEL_KEYS, true) && !str_starts_with($key, 'x-')) {
                $violations[] = \sprintf('"%s": a top-level setting the server doesn\'t allow.', $key);
            }
        }

        if (($config['name'] ?? null) !== $context->project) {
            $violations[] = \sprintf('The project must be named "%s".', $context->project);
        }

        $services = $this->map($config['services'] ?? []);

        foreach ($services as $name => $service) {
            foreach ($this->service((string) $name, $this->map($service), array_map(strval(...), array_keys($services)), $context) as $violation) {
                $violations[] = \sprintf('Service "%s": %s', $name, $violation);
            }
        }

        foreach ($this->map($config['volumes'] ?? []) as $name => $volume) {
            foreach ($this->volume($this->map($volume), $context) as $violation) {
                $violations[] = \sprintf('Volume "%s": %s', $name, $violation);
            }
        }

        foreach ($this->map($config['networks'] ?? []) as $name => $network) {
            foreach ($this->network((string) $name, $this->map($network), $context) as $violation) {
                $violations[] = \sprintf('Network "%s": %s', $name, $violation);
            }
        }

        foreach (['secrets', 'configs'] as $kind) {
            foreach ($this->map($config[$kind] ?? []) as $name => $item) {
                $item = $this->map($item);

                foreach ($this->unknown($item, 'secret', '') as $violation) {
                    $violations[] = \sprintf('%s "%s": %s', ucfirst(rtrim($kind, 's')), $name, $violation);
                }

                if ($this->true($item['external'] ?? false)) {
                    $violations[] = \sprintf('%s "%s": external ones aren\'t allowed.', ucfirst(rtrim($kind, 's')), $name);
                }

                if (isset($item['file']) && !$context->contains($this->string($item['file']))) {
                    $violations[] = \sprintf('%s "%s": its file is outside the site\'s folder.', ucfirst(rtrim($kind, 's')), $name);
                }
            }
        }

        // Labels in the server's and Docker's own namespaces, anywhere: nothing trusts them today,
        // and none may become a site's way to pass for something else. But the site's name,
        // as the server's override sets it on its containers. (com.quirecms.site and .contract are
        // the site's own: the framework sets them.)
        $own = ['com.quirecms.server.site' => $context->site];
        $walk = function (mixed $value, string $where) use (&$walk, &$violations, $own): void {
            if (!\is_array($value)) {
                return;
            }

            foreach ($value as $key => $child) {
                if ('labels' === $key) {
                    foreach (\is_array($child) ? $child : [] as $label => $text) {
                        [$name, $given] = \is_int($label) ? explode('=', $this->string($text), 2) + [1 => ''] : [$label, $this->string($text)];

                        if (1 === preg_match('/^(com\.quirecms\.server|com\.docker)\./i', $name) && (null === ($own[$name] ?? null) || $own[$name] !== $given)) {
                            $violations[] = \sprintf('%s: the label "%s" is the server\'s or Docker\'s own.', $where, $name);
                        }
                    }
                } else {
                    $walk($child, '' === $where ? (string) $key : $where.'.'.$key);
                }
            }
        };
        $walk($config, '');

        return $violations;
    }

    /**
     * @param array<array-key, mixed> $service
     * @param list<string>            $services All the project's services
     *
     * @return list<string>
     */
    private function service(string $name, array $service, array $services, PolicyContext $context): array
    {
        $violations = [];

        if (1 !== preg_match(self::SERVICE_NAME, $name)) {
            $violations[] = 'a service\'s name is lowercase letters, digits and "_" (no "-": its container\'s name could be another site\'s).';
        }

        foreach ($service as $key => $value) {
            $key = (string) $key;

            if (isset(self::FORBIDDEN_SERVICE_KEYS[$key])) {
                // An empty value (e.g. "privileged: false", "cap_add: []") asks for nothing.
                if (null !== $value && [] !== $value && '' !== $value && !$this->false($value)) {
                    $violations[] = \sprintf('"%s" %s.', $key, self::FORBIDDEN_SERVICE_KEYS[$key]);
                }
            } elseif (!\in_array($key, self::SAFE_SERVICE_KEYS, true) && !\in_array($key, self::CHECKED_SERVICE_KEYS, true) && !str_starts_with($key, 'x-')) {
                $violations[] = \sprintf('"%s" isn\'t a setting the server allows (yet).', $key);
            }
        }

        // Passed to the container's runtime as they are: harmless with runc, but nothing to need
        if ([] !== $this->map($service['annotations'] ?? [])) {
            $violations[] = '"annotations" are passed to the container\'s runtime: none are allowed.';
        }

        // A tmpfs in RAM, charged to the container's memory: not one that runs set-user-ID programs or has devices
        foreach ($this->list($service['tmpfs'] ?? []) as $tmpfs) {
            $options = explode(',', explode(':', $this->string($tmpfs), 2)[1] ?? '');

            foreach (array_intersect(array_map(trim(...), $options), ['suid', 'dev']) as $option) {
                $violations[] = \sprintf('"tmpfs: %s": the "%s" option isn\'t allowed.', $this->string($tmpfs), $option);
            }
        }

        foreach ($this->list($service['cap_add'] ?? []) as $capability) {
            $added = strtoupper($this->string($capability));

            if (!\in_array(str_starts_with($added, 'CAP_') ? substr($added, 4) : $added, self::ALLOWED_CAPABILITIES, true)) {
                $violations[] = \sprintf('"cap_add: %s" adds a Linux capability (only %s may be added).', $this->string($capability), implode(', ', self::ALLOWED_CAPABILITIES));
            }
        }

        // Any other value joins a Docker network by its name, past the checks of "networks" below: the
        // host's, the default bridge, or one of the server's own.
        $network = $this->string($service['network_mode'] ?? '');
        $sibling = str_starts_with($network, 'service:') ? substr($network, 8) : null;

        if ('' !== $network && 'none' !== $network && (null === $sibling || $sibling === $name || !\in_array($sibling, $services, true))) {
            $violations[] = \sprintf('"network_mode: %s": a service joins only its site\'s own networks, no network, or another of its services\' ("service:<name>").', $network);
        }

        foreach (['pid', 'ipc', 'uts', 'userns_mode', 'cgroup'] as $namespace) {
            $mode = $this->string($service[$namespace] ?? '');

            if ('host' === $mode || str_starts_with($mode, 'container:')) {
                $violations[] = \sprintf('"%s: %s" shares a namespace with the host or another container.', $namespace, $mode);
            }
        }

        array_push($violations, ...$this->hardening($service));

        foreach (['logging', 'blkio_config'] as $nested) {
            array_push($violations, ...$this->unknown($this->map($service[$nested] ?? []), $nested, $nested.'.'));
        }

        foreach (['secrets', 'configs'] as $kind) {
            foreach ($this->list($service[$kind] ?? []) as $reference) {
                array_push($violations, ...$this->unknown($this->map($reference), 'reference', $kind.'.'));
            }
        }

        $runtime = $this->string($service['runtime'] ?? '');

        if ('' !== $runtime && 'runc' !== $runtime) {
            $violations[] = \sprintf('"runtime: %s": only the default runtime is allowed.', $runtime);
        }

        $isolation = $this->string($service['isolation'] ?? '');

        if ('' !== $isolation && 'default' !== $isolation) {
            $violations[] = '"isolation": only the default is allowed.';
        }

        foreach ($this->list($service['security_opt'] ?? []) as $option) {
            if (1 !== preg_match('/^no-new-privileges(?:[:=]true)?\z/', $this->string($option))) {
                $violations[] = \sprintf('"security_opt: %s": only "no-new-privileges" is allowed.', $this->string($option));
            }
        }

        if ($this->true($service['oom_kill_disable'] ?? false)) {
            $violations[] = '"oom_kill_disable" lets the container take the host\'s memory.';
        }

        if (\is_int($service['oom_score_adj'] ?? null) && $service['oom_score_adj'] < 0) {
            $violations[] = '"oom_score_adj" below 0 protects the container at the others\' expense.';
        }

        foreach (['weight_device', 'device_read_bps', 'device_write_bps', 'device_read_iops', 'device_write_iops'] as $device) {
            if ([] !== $this->list($this->map($service['blkio_config'] ?? [])[$device] ?? [])) {
                $violations[] = '"blkio_config" names host devices.';

                break;
            }
        }

        $driver = $this->string($this->map($service['logging'] ?? [])['driver'] ?? '');

        if ('' !== $driver && !\in_array($driver, ['json-file', 'local', 'none'], true)) {
            $violations[] = \sprintf('"logging: %s": only the json-file, local and none drivers are allowed.', $driver);
        }

        if ([] !== $this->list($service['ports'] ?? [])) {
            $violations[] = '"ports": sites don\'t publish ports; the front door reaches them.';
        }

        foreach (['post_start', 'pre_stop'] as $hook) {
            foreach ($this->list($service[$hook] ?? []) as $handler) {
                array_push($violations, ...$this->unknown($this->map($handler), 'hook', $hook.'.'));

                if ($this->true($this->map($handler)['privileged'] ?? false)) {
                    $violations[] = \sprintf('"%s" runs a privileged command.', $hook);
                }
            }
        }

        foreach (['env_file', 'label_file'] as $files) {
            foreach ($this->list($service[$files] ?? []) as $file) {
                $path = \is_array($file) ? $this->string($file['path'] ?? '') : $this->string($file);

                if (!$context->contains($path)) {
                    $violations[] = \sprintf('"%s: %s" is outside the site\'s folder.', $files, $path);
                }
            }
        }

        $deploy = $this->map($service['deploy'] ?? []);
        $resources = $this->map($deploy['resources'] ?? []);
        array_push(
            $violations,
            ...$this->unknown($deploy, 'deploy', 'deploy.'),
            ...$this->unknown($resources, 'deploy.resources', 'deploy.resources.'),
            ...$this->unknown($this->map($resources['limits'] ?? []), 'deploy.resources.limits', 'deploy.resources.limits.'),
            ...$this->unknown($this->map($resources['reservations'] ?? []), 'deploy.resources.reservations', 'deploy.resources.reservations.'),
        );

        if ([] !== $this->list($this->map($resources['reservations'] ?? [])['devices'] ?? [])) {
            $violations[] = '"deploy.resources.reservations.devices" gives access to host devices.';
        }

        foreach ($this->list($service['volumes'] ?? []) as $mount) {
            $mount = $this->map($mount);
            $type = $this->string($mount['type'] ?? '');
            array_push(
                $violations,
                ...$this->unknown($mount, 'mount', 'volumes.'),
                ...$this->unknown($this->map($mount['volume'] ?? []), 'mount.volume', 'volumes.volume.'),
                ...$this->unknown($this->map($mount['tmpfs'] ?? []), 'mount.tmpfs', 'volumes.tmpfs.'),
            );

            if (!\in_array($type, ['volume', 'tmpfs'], true)) {
                $violations[] = \sprintf('A "%s" mount of "%s": only named volumes and tmpfs are allowed.', $type, $this->string($mount['source'] ?? ''));
            }
        }

        if (isset($service['build'])) {
            array_push($violations, ...$this->build($this->map($service['build']), $context));
        }

        array_push($violations, ...$this->images($service, $context));

        array_push($violations, ...$this->attachments($name, $this->map($service['networks'] ?? []), $context));

        return $violations;
    }

    /**
     * What every service carries, whoever wrote it (the server's override gives it to the services it
     * knows, a service a site adds says so itself): no capabilities but those added back, no gaining
     * privileges, limits on memory and processes, and one container. Without it a service has Docker's
     * defaults: NET_RAW, which spoofs other containers' addresses on the networks sites share, and no
     * limit on what it takes from the machine.
     *
     * @param array<array-key, mixed> $service
     *
     * @return list<string>
     */
    private function hardening(array $service): array
    {
        $violations = [];
        $dropped = array_map(fn (mixed $capability): string => strtoupper($this->string($capability)), $this->list($service['cap_drop'] ?? []));

        if (!\in_array('ALL', $dropped, true)) {
            $violations[] = '"cap_drop: [ALL]" is missing: every service drops Docker\'s default capabilities (NET_RAW among them).';
        }

        if ([] === array_filter($this->list($service['security_opt'] ?? []), fn (mixed $option): bool => 1 === preg_match('/^no-new-privileges(?:[:=]true)?\z/', $this->string($option)))) {
            $violations[] = '"security_opt: [no-new-privileges=true]" is missing.';
        }

        $deploy = $this->map($service['deploy'] ?? []);
        $limits = $this->map($this->map($deploy['resources'] ?? [])['limits'] ?? []);

        if (null === ($service['mem_limit'] ?? $limits['memory'] ?? null)) {
            $violations[] = '"mem_limit" is missing: every service has a memory limit.';
        }

        // Compose prints both in bytes.
        foreach (['mem_limit' => $service['mem_limit'] ?? null, 'deploy.resources.limits.memory' => $limits['memory'] ?? null] as $key => $memory) {
            if (null !== $memory && (!is_numeric($memory) || (int) $memory < 1 || (int) $memory > self::MAX_MEMORY)) {
                $violations[] = \sprintf('"%s: %s": at most %d GiB.', $key, $this->string($memory), self::MAX_MEMORY >> 30);
            }
        }

        // Swap is memory too: as much as the limit (Docker's default, left out) or up to twice it, never
        // unlimited ("-1"). The gate refuses the same, so this says it first, with the file's words.
        $memory = $service['mem_limit'] ?? $limits['memory'] ?? null;
        $swap = $service['memswap_limit'] ?? null;

        if (null !== $swap) {
            if (!is_numeric($swap) || (int) $swap < 0) {
                $violations[] = \sprintf('"memswap_limit: %s": unlimited swap isn\'t allowed. Leave it out (as much swap as memory), or give at most twice "mem_limit".', $this->string($swap));
            } elseif (is_numeric($memory) && ((int) $swap < (int) $memory || (int) $swap > 2 * (int) $memory)) {
                $violations[] = \sprintf('"memswap_limit: %s": between "mem_limit" (%s) and twice it.', $this->string($swap), $this->string($memory));
            }
        }

        foreach (array_keys($this->map($service['ulimits'] ?? [])) as $limit) {
            if (!\in_array($limit, self::ULIMITS, true)) {
                $violations[] = \sprintf('"ulimits: %s": only %s may be set.', $limit, implode(', ', self::ULIMITS));
            }
        }

        $pids = $service['pids_limit'] ?? $limits['pids'] ?? null;

        if (!is_numeric($pids) || (int) $pids < 1 || (int) $pids > self::MAX_PIDS) {
            $violations[] = \sprintf('"pids_limit" (1 to %d) is missing: every service has a limit on its processes.', self::MAX_PIDS);
        }

        if (\array_key_exists('stop_grace_period', $service)) {
            $grace = self::seconds($service['stop_grace_period']);

            if (null === $grace || $grace > self::MAX_STOP_GRACE_SECONDS) {
                $violations[] = \sprintf('"stop_grace_period: %s": at most %d seconds.', $this->string($service['stop_grace_period']), self::MAX_STOP_GRACE_SECONDS);
            }
        }

        foreach (['scale' => $service['scale'] ?? null, 'deploy.replicas' => $deploy['replicas'] ?? null] as $key => $count) {
            if (is_numeric($count) && (int) $count > 1) {
                $violations[] = \sprintf('"%s: %d": a site runs one container of each service.', $key, (int) $count);
            }
        }

        return $violations;
    }

    /**
     * The names of the images a service builds are the site's own: "quire-sites/<project>/…", which no
     * other project's can be (project names have no "/"). Another site's name would have its next start
     * (an undo, a rollback, a new domain) run this site's code with its secrets and domains. And no
     * service runs an image of another site's.
     *
     * @param array<array-key, mixed> $service
     *
     * @return list<string>
     */
    private function images(array $service, PolicyContext $context): array
    {
        $violations = [];
        $image = $this->string($service['image'] ?? '');
        $own = '#^'.preg_quote(PolicyContext::IMAGES.$context->project.'/', '#').'[a-z0-9]([a-z0-9._-]{0,126})(:[A-Za-z0-9_][A-Za-z0-9._-]{0,127})?\z#';

        if (isset($service['build'])) {
            if (1 !== preg_match($own, $image)) {
                $violations[] = \sprintf('the image it builds is named "%s": a site\'s images are named "%s%s/<name>".', $image, PolicyContext::IMAGES, $context->project);
            }

            foreach ($this->list($this->map($service['build'])['tags'] ?? []) as $tag) {
                if (1 !== preg_match($own, $this->string($tag))) {
                    $violations[] = \sprintf('its build is tagged "%s": a site\'s images are named "%s%s/<name>".', $this->string($tag), PolicyContext::IMAGES, $context->project);
                }
            }
        } elseif (str_starts_with($image, PolicyContext::IMAGES) && 1 !== preg_match($own, $image)) {
            $violations[] = \sprintf('"image: %s" is another site\'s.', $image);
        }

        return $violations;
    }

    /**
     * @param array<array-key, mixed> $build
     *
     * @return list<string>
     */
    private function build(array $build, PolicyContext $context): array
    {
        $violations = $this->unknown($build, 'build', 'build.');
        $buildContext = $this->string($build['context'] ?? '');

        if (!$context->contains($buildContext)) {
            $violations[] = \sprintf('it builds from "%s", outside the site\'s folder.', $buildContext);
        } elseif (isset($build['dockerfile']) && !$context->contains(str_starts_with($this->string($build['dockerfile']), '/') ? $this->string($build['dockerfile']) : rtrim($buildContext, '/').'/'.$this->string($build['dockerfile']))) {
            // Compose keeps an absolute one as it is: relative to the context it's another file.
            $violations[] = 'its Dockerfile is outside the site\'s folder.';
        }

        foreach (['additional_contexts' => 'reads other build contexts', 'ssh' => 'forwards SSH keys', 'secrets' => 'reads build secrets', 'entitlements' => 'asks for build entitlements', 'cache_to' => 'writes a build cache', 'cache_from' => 'reads a build cache', 'privileged' => 'builds privileged'] as $key => $what) {
            $value = $build[$key] ?? null;

            if (null !== $value && false !== $value && [] !== $value && !$this->false($value)) {
                $violations[] = \sprintf('its build %s ("%s").', $what, $key);
            }
        }

        $network = $this->string($build['network'] ?? '');

        if ('' !== $network && !\in_array($network, ['default', 'none'], true)) {
            $violations[] = \sprintf('its build uses the network "%s".', $network);
        }

        $isolation = $this->string($build['isolation'] ?? '');

        if ('' !== $isolation && 'default' !== $isolation) {
            $violations[] = 'its build asks for another isolation.';
        }

        return $violations;
    }

    /**
     * @param array<array-key, mixed> $networks
     *
     * @return list<string>
     */
    private function attachments(string $service, array $networks, PolicyContext $context): array
    {
        $violations = [];

        foreach ($networks as $network => $attachment) {
            $network = (string) $network;
            $attachment = $this->map($attachment);

            foreach ($this->unknown($attachment, 'attachment', '') as $violation) {
                $violations[] = \sprintf('on the network "%s", %s', $network, $violation);
            }

            if (!$context->isSharedNetwork($network)) {
                continue;
            }

            $allowed = $context->aliases($network, $service);

            if (null === $allowed) {
                $violations[] = \sprintf('it may not join the shared network "%s".', $network);

                continue;
            }

            foreach ($this->list($attachment['aliases'] ?? []) as $alias) {
                if (!\in_array($this->string($alias), $allowed, true)) {
                    $violations[] = \sprintf('the alias "%s" on the shared network "%s" isn\'t one of its own.', $this->string($alias), $network);
                }
            }

            foreach (['ipv4_address', 'ipv6_address', 'link_local_ips', 'driver_opts', 'mac_address'] as $fixed) {
                if (isset($attachment[$fixed]) && [] !== $attachment[$fixed] && '' !== $attachment[$fixed]) {
                    $violations[] = \sprintf('"%s" on the shared network "%s" isn\'t allowed.', $fixed, $network);
                }
            }
        }

        return $violations;
    }

    /**
     * @param array<array-key, mixed> $volume
     *
     * @return list<string>
     */
    private function volume(array $volume, PolicyContext $context): array
    {
        $violations = $this->unknown($volume, 'volume', '');

        if ($this->true($volume['external'] ?? false)) {
            $violations[] = 'external volumes aren\'t allowed: they may belong to others.';
        } elseif (!$context->ownsName($this->string($volume['name'] ?? ''))) {
            $violations[] = \sprintf('its name "%s" isn\'t in the project\'s own ("%s_…").', $this->string($volume['name'] ?? ''), $context->project);
        }

        $driver = $this->string($volume['driver'] ?? '');

        if ('' !== $driver && 'local' !== $driver) {
            $violations[] = \sprintf('the "%s" driver isn\'t allowed.', $driver);
        }

        if ([] !== $this->map($volume['driver_opts'] ?? [])) {
            $violations[] = '"driver_opts" aren\'t allowed (a local volume with them can mount host paths).';
        }

        return $violations;
    }

    /**
     * @param array<array-key, mixed> $network
     *
     * @return list<string>
     */
    private function network(string $key, array $network, PolicyContext $context): array
    {
        $name = $this->string($network['name'] ?? $key);
        $violations = $this->unknown($network, 'network', '');

        if ($this->true($network['external'] ?? false)) {
            return $context->isSharedNetwork($name) && $name === $key ? $violations : [...$violations, \sprintf('the external network "%s" isn\'t one the server shares.', $name)];
        }

        $ipam = $this->map($network['ipam'] ?? []);
        array_push($violations, ...$this->unknown($ipam, 'network.ipam', 'ipam.'));
        $pools = $this->list($ipam['config'] ?? []);

        // As the gate has it: with addresses of its own, each network names its subnet among them
        // (Docker's pools would give it anyone's, and run out at about 30 networks)
        if ($context->subnet instanceof Ipv4Cidr && ([] === $pools || [] !== array_filter($pools, fn (mixed $pool): bool => !isset($this->map($pool)['subnet'])))) {
            $violations[] = \sprintf('it names no subnet: a site\'s networks get their addresses from its own (%s), which its "default" network has already.', $context->subnet);
        }

        foreach ($pools as $pool) {
            $pool = $this->map($pool);
            array_push($violations, ...$this->unknown($pool, 'network.ipam.config', 'ipam.config.'));
            array_push($violations, ...$this->addresses($pool, $context));
        }

        $ipamDriver = $this->string($ipam['driver'] ?? '');

        if ('' !== $ipamDriver && 'default' !== $ipamDriver) {
            $violations[] = \sprintf('the IPAM driver "%s" isn\'t allowed (a plugin runs on the host).', $ipamDriver);
        }

        if ([] !== $this->map($ipam['options'] ?? [])) {
            $violations[] = '"ipam.options" aren\'t allowed.';
        }

        if ($context->isSharedNetwork($name) || !$context->ownsName($name)) {
            $violations[] = \sprintf('its name "%s" isn\'t in the project\'s own ("%s_…").', $name, $context->project);
        }

        $driver = $this->string($network['driver'] ?? '');

        if ('' !== $driver && 'bridge' !== $driver) {
            $violations[] = \sprintf('the "%s" driver isn\'t allowed.', $driver);
        }

        if ([] !== $this->map($network['driver_opts'] ?? [])) {
            $violations[] = '"driver_opts" aren\'t allowed.';
        }

        return $violations;
    }

    /**
     * A pool's addresses stay in the site's own (its project's /27, which the server planned): any
     * other could take another site's, or a range the host routes elsewhere (a VPN), off the machine.
     *
     * @param array<array-key, mixed> $pool
     *
     * @return list<string>
     */
    private function addresses(array $pool, PolicyContext $context): array
    {
        $violations = [];
        $own = $context->subnet instanceof Ipv4Cidr ? 'its own are '.$context->subnet : 'none of its own yet';

        foreach (['subnet', 'ip_range'] as $key) {
            if (!isset($pool[$key])) {
                continue;
            }

            try {
                $cidr = Ipv4Cidr::parse($this->string($pool[$key]));
                $inside = $context->subnet instanceof Ipv4Cidr && $context->subnet->contains($cidr);
            } catch (\InvalidArgumentException) {
                $inside = false;
            }

            if (!$inside) {
                $violations[] = \sprintf('"ipam.config.%s: %s" isn\'t in the site\'s addresses (%s).', $key, $this->string($pool[$key]), $own);
            }
        }

        foreach (['gateway' => $pool['gateway'] ?? null, ...array_map(static fn (mixed $address): mixed => $address, \is_array($pool['aux_addresses'] ?? null) ? $pool['aux_addresses'] : [])] as $key => $address) {
            if (null === $address) {
                continue;
            }

            $number = ip2long($this->string($address));

            if (false === $number || !$context->subnet instanceof Ipv4Cidr || $number < $context->subnet->network || $number > $context->subnet->last()) {
                $violations[] = \sprintf('"ipam.config.%s: %s" isn\'t in the site\'s addresses (%s).', 'gateway' === $key ? 'gateway' : 'aux_addresses', $this->string($address), $own);
            }
        }

        return $violations;
    }

    /**
     * The settings of a map that aren't allowed at its level (extensions, "x-…", are).
     *
     * @param array<array-key, mixed> $map
     *
     * @return list<string>
     */
    private function unknown(array $map, string $level, string $prefix): array
    {
        $violations = [];

        foreach (array_keys($map) as $key) {
            $key = (string) $key;

            if (!\in_array($key, self::NESTED_KEYS[$level], true) && !str_starts_with($key, 'x-')) {
                $violations[] = \sprintf('"%s%s" isn\'t a setting the server allows (yet).', $prefix, $key);
            }
        }

        return $violations;
    }

    /**
     * A boolean, however it's written ("true", 1, "yes": YAML and Compose take them all).
     */
    private function true(mixed $value): bool
    {
        return true === $value || 1 === $value || (\is_string($value) && \in_array(strtolower(trim($value)), ['true', '1', 'yes', 'y', 'on'], true));
    }

    /**
     * A duration as Compose prints it (Go's: "30s", "1m30s", "1.5s", "500ms"), in seconds; null when it
     * isn't one.
     */
    public static function seconds(mixed $duration): ?float
    {
        if (!\is_string($duration) || 1 !== preg_match('/^(?:\d+(?:\.\d+)?(?:h|m|s|ms|us|µs|ns))+\z/u', $duration)) {
            return null;
        }

        $units = ['h' => 3600, 'm' => 60, 's' => 1, 'ms' => 1e-3, 'us' => 1e-6, 'µs' => 1e-6, 'ns' => 1e-9];
        preg_match_all('/(\d+(?:\.\d+)?)(h|ms|m|s|us|µs|ns)/u', $duration, $parts, \PREG_SET_ORDER);

        return array_sum(array_map(static fn (array $part): float => (float) $part[1] * $units[$part[2]], $parts));
    }

    private function false(mixed $value): bool
    {
        return false === $value || 0 === $value || (\is_string($value) && \in_array(strtolower(trim($value)), ['false', '0', 'no', 'n', 'off'], true));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $value): array
    {
        return \is_array($value) ? array_values($value) : (null === $value || '' === $value ? [] : [$value]);
    }

    private function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
