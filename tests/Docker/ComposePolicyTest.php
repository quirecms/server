<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Server\Docker\ComposePolicy;
use Quire\Server\Docker\PolicyContext;
use Quire\Server\Network\Ipv4Cidr;

/**
 * The agent's gate. The configurations are shaped like "docker compose config --format json
 * --no-env-resolution" prints them (checked against Compose 5.6): a site made from the skeleton with
 * the server's override, and every way we know of to reach the host or other sites from it.
 */
final class ComposePolicyTest extends TestCase
{
    private string $root;
    private string $site;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-policy-'.bin2hex(random_bytes(6));
        $this->site = $this->root.'/sites/jane';
        mkdir($this->site, 0o700, true);
        mkdir($this->root.'/sites/other', 0o700, true);
        touch($this->root.'/sites/other/prod.env');
        touch($this->site.'/prod.env');
        // A link inside the site's folder to another site's secrets.
        symlink($this->root.'/sites/other/prod.env', $this->site.'/innocent.env');
        symlink($this->root.'/sites/other', $this->site.'/linked-folder');
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (['sites/jane/innocent.env', 'sites/jane/linked-folder', 'sites/jane/prod.env', 'sites/other/prod.env'] as $file) {
            @unlink($this->root.'/'.$file);
        }

        foreach (['sites/jane', 'sites/other', 'sites', ''] as $folder) {
            @rmdir($this->root.'/'.$folder);
        }
    }

    public function testASiteFromTheSkeletonWithTheServersOverridePasses(): void
    {
        self::assertSame([], $this->violations($this->site()));
    }

    /**
     * Changes to a valid configuration, each giving a site a way to the host or to others.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function hostile(): iterable
    {
        yield 'privileged' => [['services' => ['php' => ['privileged' => true]]], '"privileged" runs privileged'];
        // Its container would be "jane-blog-php-1": site "jane-blog"'s php container.
        yield 'a service name with a dash' => [['services' => ['blog-php' => ['image' => 'alpine:3.22']]], 'Service "blog-php": a service\'s name is lowercase letters, digits and "_"'];
        yield 'a service name in capitals' => [['services' => ['PHP' => ['image' => 'alpine:3.22']]], 'Service "PHP": a service\'s name is lowercase letters'];
        yield 'more memory than the gate allows' => [['services' => ['php' => ['mem_limit' => (string) (65 << 30)]]], '"mem_limit: 69793218560": at most 64 GiB.'];
        yield 'more memory than the gate allows, under deploy' => [['services' => ['php' => ['deploy' => ['resources' => ['limits' => ['memory' => (string) (65 << 30)]]]]]], '"deploy.resources.limits.memory: 69793218560": at most 64 GiB.'];
        // Swap is memory too (the gate refuses the same from YorvoGate 0.4 on)
        yield 'unlimited swap' => [['services' => ['php' => ['memswap_limit' => '-1']]], '"memswap_limit: -1": unlimited swap isn\'t allowed'];
        yield 'more swap than twice the memory' => [['services' => ['php' => ['memswap_limit' => (string) (3 << 30)]]], '"memswap_limit: 3221225472": between "mem_limit" (1073741824) and twice it.'];
        // A service that takes long to stop would hold the server's updates and restores up
        yield 'a stop grace period over 2 minutes' => [['services' => ['worker' => ['stop_grace_period' => '2m1s']]], '"stop_grace_period: 2m1s": at most 120 seconds.'];
        yield 'a stop grace period in hours' => [['services' => ['php' => ['stop_grace_period' => '1h0m0s']]], '"stop_grace_period: 1h0m0s": at most 120 seconds.'];
        yield 'a stop grace period that isn\'t a duration' => [['services' => ['worker' => ['stop_grace_period' => '30 seconds']]], '"stop_grace_period: 30 seconds": at most 120 seconds.'];
        yield 'less than the memory' => [['services' => ['php' => ['memswap_limit' => (string) (512 << 20)]]], 'between "mem_limit" (1073741824) and twice it.'];
        yield 'real-time priority' => [['services' => ['php' => ['ulimits' => ['rtprio' => 99]]]], '"ulimits: rtprio": only nofile, nproc, core, stack may be set.'];
        yield 'locked memory' => [['services' => ['php' => ['ulimits' => ['memlock' => -1]]]], '"ulimits: memlock"'];
        yield 'privileged, as a string' => [['services' => ['php' => ['privileged' => 'yes']]], '"privileged" runs privileged'];
        // Below a service's settings, fail-closed at every level: a new setting there may have host powers.
        yield 'a setting the server doesn\'t know, in a build' => [['services' => ['php' => ['build' => ['some_future_key' => true]]]], '"build.some_future_key" isn\'t a setting the server allows (yet)'];
        yield '… in deploy' => [['services' => ['php' => ['deploy' => ['some_future_key' => true]]]], '"deploy.some_future_key" isn\'t a setting'];
        yield '… in deploy\'s resources' => [['services' => ['php' => ['deploy' => ['resources' => ['limits' => ['some_future_key' => 1]]]]]], '"deploy.resources.limits.some_future_key" isn\'t a setting'];
        yield '… in a mount' => [['services' => ['php' => ['volumes' => [0 => ['some_future_key' => true]]]]], '"volumes.some_future_key" isn\'t a setting'];
        yield '… in a mount\'s volume options' => [['services' => ['php' => ['volumes' => [0 => ['volume' => ['some_future_key' => true]]]]]], '"volumes.volume.some_future_key" isn\'t a setting'];
        yield '… in a network it joins' => [['services' => ['php' => ['networks' => ['quire-edge' => ['some_future_key' => true]]]]], 'on the network "quire-edge", "some_future_key" isn\'t a setting'];
        yield '… in logging' => [['services' => ['php' => ['logging' => ['driver' => 'json-file', 'some_future_key' => true]]]], '"logging.some_future_key" isn\'t a setting'];
        yield '… in a hook' => [['services' => ['php' => ['post_start' => [['command' => ['id'], 'some_future_key' => true]]]]], '"post_start.some_future_key" isn\'t a setting'];
        yield '… in a secret it uses' => [['services' => ['php' => ['secrets' => [['source' => 'key', 'some_future_key' => true]]]]], '"secrets.some_future_key" isn\'t a setting'];
        yield '… in a volume' => [['volumes' => ['caddy_data' => ['some_future_key' => true]]], 'Volume "caddy_data": "some_future_key" isn\'t a setting'];
        yield '… in a network' => [['networks' => ['default' => ['some_future_key' => true]]], 'Network "default": "some_future_key" isn\'t a setting'];
        yield '… in a network\'s IPAM' => [['networks' => ['default' => ['ipam' => ['some_future_key' => true]]]], '"ipam.some_future_key" isn\'t a setting'];
        yield '… in a top-level secret' => [['secrets' => ['key' => ['file' => '/x', 'some_future_key' => true]]], 'Secret "key": "some_future_key" isn\'t a setting'];
        // Rules no test held before (each could be deleted with every test still passing)
        yield 'another network, external, named by its key' => [['networks' => ['blog_default' => ['name' => 'blog_default', 'external' => true]]], 'the external network "blog_default" isn\'t one the server shares'];
        yield 'a security option that only ends like no-new-privileges' => [['services' => ['php' => ['security_opt' => ['no-new-privileges:true', 'seccomp=/etc/no-new-privileges']]]], '"security_opt: seccomp=/etc/no-new-privileges": only "no-new-privileges" is allowed'];
        yield 'a security option, as one string' => [['services' => ['php' => ['security_opt' => 'seccomp=unconfined']]], '"security_opt: seccomp=unconfined"'];
        yield 'a capability, as one string' => [['services' => ['php' => ['cap_add' => 'SYS_ADMIN']]], '"cap_add: SYS_ADMIN"'];
        yield 'oom_kill_disable' => [['services' => ['php' => ['oom_kill_disable' => true]]], '"oom_kill_disable" lets the container take the host\'s memory'];
        yield 'oom_score_adj below 0' => [['services' => ['php' => ['oom_score_adj' => -1]]], '"oom_score_adj" below 0'];
        yield 'another isolation' => [['services' => ['php' => ['isolation' => 'hyperv']]], '"isolation": only the default is allowed'];
        yield 'another isolation, for the build' => [['services' => ['php' => ['build' => ['isolation' => 'hyperv']]]], 'its build asks for another isolation'];
        yield 'a host device\'s I/O' => [['services' => ['php' => ['blkio_config' => ['device_read_bps' => [['path' => '/dev/sda', 'rate' => '1mb']]]]]], '"blkio_config" names host devices'];
        yield 'a network\'s driver options' => [['networks' => ['default' => ['driver_opts' => ['com.docker.network.bridge.name' => 'docker0']]]], 'Network "default": "driver_opts" aren\'t allowed'];
        yield 'an absolute Dockerfile' => [['services' => ['php' => ['build' => ['dockerfile' => '/srv/quire/sites/blog/Dockerfile']]]], 'its Dockerfile is outside the site\'s folder'];
        yield 'an IPAM plugin' => [['networks' => ['default' => ['ipam' => ['driver' => 'evil-plugin']]]], 'the IPAM driver "evil-plugin" isn\'t allowed'];
        yield 'oom_kill_disable, as a string' => [['services' => ['php' => ['oom_kill_disable' => 'true']]], '"oom_kill_disable" lets the container take the host\'s memory'];
        yield 'a privileged hook, as a string' => [['services' => ['php' => ['post_start' => [['command' => ['id'], 'privileged' => 'yes']]]]], '"post_start" runs a privileged command'];
        yield 'capabilities' => [['services' => ['php' => ['cap_add' => ['NET_BIND_SERVICE', 'SYS_ADMIN']]]], '"cap_add: SYS_ADMIN" adds a Linux capability'];
        yield 'capabilities, spelled CAP_' => [['services' => ['php' => ['cap_add' => ['CAP_SYS_PTRACE']]]], '"cap_add: CAP_SYS_PTRACE"'];
        yield 'all capabilities' => [['services' => ['php' => ['cap_add' => ['ALL']]]], '"cap_add: ALL"'];
        yield 'host PID' => [['services' => ['php' => ['pid' => 'host']]], '"pid: host"'];
        yield 'host network' => [['services' => ['php' => ['network_mode' => 'host']]], '"network_mode: host"'];
        yield 'another container\'s network' => [['services' => ['php' => ['network_mode' => 'container:quire-server-agent-1']]], '"network_mode: container:quire-server-agent-1"'];
        yield 'the docker-proxy\'s network' => [['services' => ['php' => ['network_mode' => 'quire-docker']]], '"network_mode: quire-docker"'];
        yield 'the database\'s network, past its checks' => [['services' => ['php' => ['network_mode' => 'quire-data']]], '"network_mode: quire-data"'];
        yield 'Docker\'s default bridge' => [['services' => ['php' => ['network_mode' => 'bridge']]], '"network_mode: bridge"'];
        yield 'Docker\'s default network, by its other name' => [['services' => ['php' => ['network_mode' => 'default']]], '"network_mode: default"'];
        yield 'a service the site doesn\'t have' => [['services' => ['php' => ['network_mode' => 'service:quire-server-agent']]], '"network_mode: service:quire-server-agent"'];
        yield 'its own network, in a loop' => [['services' => ['php' => ['network_mode' => 'service:php']]], '"network_mode: service:php"'];
        yield 'another site\'s image, built' => [['services' => ['php' => ['image' => 'quire-sites/blog/php-prod']]], 'the image it builds is named "quire-sites/blog/php-prod"'];
        yield 'an image whose name a site prefix could share' => [['services' => ['php' => ['image' => 'jane-php-prod']]], 'a site\'s images are named "quire-sites/jane/<name>"'];
        yield 'another site\'s image, as a build tag' => [['services' => ['php' => ['build' => ['tags' => ['quire-sites/blog/php-prod:latest']]]]], 'its build is tagged "quire-sites/blog/php-prod:latest"'];
        yield 'the agent\'s image (installed from a checkout, it runs by that name)' => [['services' => ['php' => ['image' => 'quire-server-agent']]], 'the image it builds is named "quire-server-agent"'];
        yield 'another site\'s image, run' => [['services' => ['worker' => ['build' => null, 'image' => 'quire-sites/blog/php-prod']]], '"image: quire-sites/blog/php-prod" is another site\'s'];
        yield 'a service with Docker\'s default capabilities (NET_RAW)' => [['services' => ['sidecar' => ['image' => 'alpine:3.22', 'network_mode' => 'service:php']]], 'Service "sidecar": "cap_drop: [ALL]" is missing'];
        yield 'a service that may gain privileges' => [['services' => ['sidecar' => ['image' => 'alpine:3.22', 'cap_drop' => ['ALL'], 'mem_limit' => '64m', 'pids_limit' => 16]]], 'Service "sidecar": "security_opt: [no-new-privileges=true]" is missing'];
        yield 'no memory limit' => [['services' => ['php' => ['mem_limit' => null]]], 'Service "php": "mem_limit" is missing'];
        yield 'too many processes' => [['services' => ['php' => ['pids_limit' => 100000]]], 'Service "php": "pids_limit" (1 to 4096) is missing'];
        yield 'many of a service' => [['services' => ['worker' => ['scale' => 50]]], '"scale: 50": a site runs one container of each service'];
        yield 'many replicas' => [['services' => ['worker' => ['deploy' => ['replicas' => 20]]]], '"deploy.replicas: 20"'];
        yield 'raw packets' => [['services' => ['php' => ['cap_add' => ['NET_RAW']]]], '"cap_add: NET_RAW"'];
        yield 'host IPC' => [['services' => ['php' => ['ipc' => 'host']]], '"ipc: host"'];
        yield 'host user namespace' => [['services' => ['php' => ['userns_mode' => 'host']]], '"userns_mode: host"'];
        yield 'host cgroup' => [['services' => ['php' => ['cgroup' => 'host']]], '"cgroup: host"'];
        yield 'devices' => [['services' => ['php' => ['devices' => [['source' => '/dev/sda', 'target' => '/dev/sda', 'permissions' => 'rwm']]]]], '"devices" gives access to host devices'];
        yield 'GPUs' => [['services' => ['php' => ['gpus' => [['count' => -1]]]]], '"gpus"'];
        yield 'AppArmor off' => [['services' => ['php' => ['security_opt' => ['apparmor=unconfined']]]], '"security_opt: apparmor=unconfined"'];
        yield 'seccomp off' => [['services' => ['php' => ['security_opt' => ['seccomp:unconfined']]]], '"security_opt: seccomp:unconfined"'];
        yield 'kernel parameters' => [['services' => ['php' => ['sysctls' => ['net.ipv4.ip_forward' => '1']]]], '"sysctls"'];
        yield 'another runtime' => [['services' => ['php' => ['runtime' => 'nvidia']]], '"runtime: nvidia"'];
        yield 'cgroup parent' => [['services' => ['php' => ['cgroup_parent' => '/']]], '"cgroup_parent"'];
        yield 'the Docker socket (Compose 2.37+)' => [['services' => ['php' => ['use_api_socket' => true]]], '"use_api_socket" hands the container the Docker socket'];
        yield 'a provider program' => [['services' => ['php' => ['provider' => ['type' => 'awesomecloud']]]], '"provider" runs a program'];
        yield 'a privileged hook' => [['services' => ['php' => ['post_start' => [['command' => ['id'], 'privileged' => true]]]]], '"post_start" runs a privileged command'];
        yield 'a host name of its own' => [['services' => ['php' => ['hostname' => 'php-host']]], '"hostname" sets the name the container gives itself'];
        yield 'a domain name of its own' => [['services' => ['php' => ['domainname' => 'site.example']]], '"domainname" sets the domain'];
        yield 'a fixed container name' => [['services' => ['php' => ['container_name' => 'quire-server-database-1']]], '"container_name"'];
        yield 'other containers\' volumes' => [['services' => ['php' => ['volumes_from' => ['container:quire-server-database-1']]]], '"volumes_from"'];
        yield 'legacy links' => [['services' => ['php' => ['links' => ['database']]]], '"links"'];
        yield 'published ports' => [['services' => ['php' => ['ports' => [['target' => 80, 'published' => '80', 'protocol' => 'tcp']]]]], '"ports"'];
        yield 'syslog to the host' => [['services' => ['php' => ['logging' => ['driver' => 'syslog']]]], '"logging: syslog"'];
        yield 'out-of-memory protection' => [['services' => ['php' => ['oom_score_adj' => -1000]]], '"oom_score_adj" below 0'];
        yield 'GPU reservations' => [['services' => ['php' => ['deploy' => ['resources' => ['reservations' => ['devices' => [['capabilities' => ['gpu']]]]]]]]], 'reservations.devices'];
        yield 'an unknown setting' => [['services' => ['php' => ['brand_new_power' => true]]], '"brand_new_power" isn\'t a setting the server allows'];
        yield 'an unknown top-level setting' => [['models' => ['llm' => ['model' => 'ai/x']]], '"models": a top-level setting the server doesn\'t allow'];
        yield 'another project name' => [['name' => 'quire-server'], 'The project must be named "jane"'];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('hostile')]
    public function testWhatReachesTheHostIsRefused(array $change, string $expected): void
    {
        $violations = $this->violations(array_replace_recursive($this->site(), $change));

        self::assertNotSame([], $violations);
        self::assertStringContainsString($expected, implode("\n", $violations));
    }

    public function testAStopGracePeriodUpToTwoMinutesIsAllowed(): void
    {
        foreach (['2m0s', '120s', '1m30s', '1.5s', '500ms'] as $grace) {
            self::assertSame([], $this->violations(array_replace_recursive($this->site(), ['services' => ['worker' => ['stop_grace_period' => $grace]]])), $grace);
        }

        self::assertSame(90.0, ComposePolicy::seconds('1m30s'));
        self::assertSame(0.5, ComposePolicy::seconds('500ms'));
        self::assertNull(ComposePolicy::seconds(30));
        self::assertNull(ComposePolicy::seconds(''));
    }

    public function testSwapUpToTwiceTheMemoryIsAllowed(): void
    {
        foreach ([1 << 30, 2 << 30] as $swap) {
            self::assertSame([], $this->violations(array_replace_recursive($this->site(), ['services' => ['php' => ['memswap_limit' => (string) $swap]]])), (string) $swap);
        }
    }

    public function testHostPathsAndOtherProjectsDataCantBeMounted(): void
    {
        // (The site's own three volumes are at 0 to 2: these come after.)
        $config = array_replace_recursive($this->site(), [
            'services' => ['php' => ['volumes' => [
                3 => ['type' => 'bind', 'source' => '/', 'target' => '/host', 'bind' => []],
                4 => ['type' => 'bind', 'source' => $this->site.'/data', 'target' => '/data'],
                5 => ['type' => 'npipe', 'source' => '\\\\.\\pipe\\docker_engine', 'target' => '/pipe'],
                6 => ['type' => 'volume', 'source' => 'stolen', 'target' => '/stolen', 'volume' => []],
            ]]],
            'volumes' => [
                'stolen' => ['name' => 'other_storage_data', 'external' => true],
                'renamed' => ['name' => 'other_storage_data'],
                'sneaky' => ['name' => 'jane_sneaky', 'driver_opts' => ['type' => 'none', 'o' => 'bind', 'device' => '/']],
                'plugin' => ['name' => 'jane_plugin', 'driver' => 'sshfs'],
            ],
        ]);

        $violations = implode("\n", $this->violations($config));

        self::assertStringContainsString('A "bind" mount of "/"', $violations);
        self::assertStringContainsString(\sprintf('A "bind" mount of "%s/data"', $this->site), $violations, 'Even inside the site\'s folder: the container could replace its files.');
        self::assertStringContainsString('A "npipe" mount', $violations);
        self::assertStringContainsString('Volume "stolen": external volumes aren\'t allowed', $violations);
        self::assertStringContainsString('Volume "renamed": its name "other_storage_data" isn\'t in the project\'s own', $violations);
        self::assertStringContainsString('Volume "sneaky": "driver_opts" aren\'t allowed', $violations);
        self::assertStringContainsString('Volume "plugin": the "sshfs" driver', $violations);
    }

    public function testFilesOutsideTheSiteCantBeRead(): void
    {
        $config = array_replace_recursive($this->site(), [
            'services' => [
                'php' => ['env_file' => [['path' => $this->root.'/sites/other/prod.env'], ['path' => $this->site.'/innocent.env'], ['path' => $this->site.'/linked-folder/prod.env'], ['path' => $this->site.'/../other/prod.env'], ['path' => 'relative.env'], ['path' => $this->site.'/prod.env']]],
                'worker' => ['label_file' => ['/etc/passwd']],
            ],
            'secrets' => ['server' => ['file' => '/srv/quire/server/server.env'], 'remote' => ['name' => 'x', 'external' => true], 'own' => ['file' => $this->site.'/prod.env']],
            'configs' => ['hosts' => ['file' => '/etc/hosts']],
        ]);

        $violations = $this->violations($config);
        $text = implode("\n", $violations);

        self::assertStringContainsString(\sprintf('"env_file: %s/sites/other/prod.env" is outside', $this->root), $text);
        self::assertStringContainsString(\sprintf('"env_file: %s/innocent.env" is outside', $this->site), $text, 'A symbolic link to another site\'s secrets.');
        self::assertStringContainsString(\sprintf('"env_file: %s/linked-folder/prod.env" is outside', $this->site), $text, 'A linked folder.');
        self::assertStringContainsString('/../other/prod.env" is outside', $text);
        self::assertStringContainsString('"env_file: relative.env" is outside', $text, 'Paths must be absolute, as Compose resolves them.');
        self::assertStringNotContainsString(\sprintf('"env_file: %s/prod.env"', $this->site), $text, 'The site\'s own file is fine.');
        self::assertStringContainsString('"label_file: /etc/passwd" is outside', $text);
        self::assertStringContainsString('Secret "server": its file is outside', $text);
        self::assertStringContainsString('Secret "remote": external ones', $text);
        self::assertStringNotContainsString('Secret "own"', $text);
        self::assertStringContainsString('Config "hosts": its file is outside', $text);
    }

    public function testBuildsStayInTheSitesFolder(): void
    {
        $config = array_replace_recursive($this->site(), ['services' => [
            'php' => ['build' => ['context' => '/', 'dockerfile' => 'Dockerfile']],
            'worker' => ['build' => ['context' => $this->site, 'dockerfile' => '../other/Dockerfile', 'additional_contexts' => ['x' => '/etc'], 'ssh' => ['default'], 'secrets' => ['s'], 'entitlements' => ['network.host'], 'cache_to' => ['type=local,dest=/tmp'], 'network' => 'host', 'privileged' => true]],
        ]]);

        $text = implode("\n", $this->violations($config));

        self::assertStringContainsString('Service "php": it builds from "/", outside', $text);
        self::assertStringContainsString('Service "worker": its Dockerfile is outside', $text);

        foreach (['additional_contexts', 'ssh', 'secrets', 'entitlements', 'cache_to', 'privileged'] as $key) {
            self::assertStringContainsString(\sprintf('("%s")', $key), $text);
        }

        self::assertStringContainsString('its build uses the network "host"', $text);
    }

    public function testSharedNetworksOnlyWithTheSitesOwnNames(): void
    {
        // Taking another site's domain on the front door's network, or the database's name on the database's network.
        $config = array_replace_recursive($this->site(), [
            'services' => [
                'php' => ['networks' => ['quire-edge' => ['aliases' => [2 => 'other.example']]]],
                'worker' => ['networks' => ['quire-data' => ['aliases' => ['quire-database'], 'ipv4_address' => '172.30.0.5']]],
                'evil' => ['image' => 'alpine', 'networks' => ['quire-edge' => []]],
            ],
            'networks' => [
                'sneaky' => ['name' => 'quire-server_default', 'external' => true],
                'own-renamed' => ['name' => 'other_default'],
                'macvlan' => ['name' => 'jane_macvlan', 'driver' => 'macvlan'],
                'quire-edge-copy' => ['name' => 'quire-edge'],
            ],
        ]);

        $text = implode("\n", $this->violations($config));

        self::assertStringContainsString('Service "php": the alias "other.example" on the shared network "quire-edge" isn\'t one of its own', $text);
        self::assertStringContainsString('Service "worker": the alias "quire-database" on the shared network "quire-data"', $text);
        self::assertStringContainsString('Service "worker": "ipv4_address" on the shared network "quire-data"', $text);
        self::assertStringContainsString('Service "evil": it may not join the shared network "quire-edge"', $text);
        self::assertStringContainsString('Network "sneaky": the external network "quire-server_default" isn\'t one the server shares', $text);
        self::assertStringContainsString('Network "own-renamed": its name "other_default"', $text);
        self::assertStringContainsString('Network "macvlan": the "macvlan" driver', $text);
        self::assertStringContainsString('Network "quire-edge-copy": its name "quire-edge"', $text, 'A network of its own can\'t take a shared one\'s name.');
    }

    public function testTheServersAndDockersLabelsArentASitesToSet(): void
    {
        $config = array_replace_recursive($this->site(), ['services' => ['php' => ['labels' => ['com.quirecms.server.site' => 'kim', 'com.quirecms.server.database-upgrade' => '19', 'com.quirecms.contract' => '1']], 'worker' => ['labels' => ['com.docker.compose.project=kim'], 'build' => ['labels' => ['com.quirecms.server.builder' => 'x']]]], 'volumes' => ['storage_data' => ['labels' => ['com.quirecms.server.link' => 'yes']]]]);
        $text = implode("\n", $this->violations($config));

        self::assertStringContainsString('services.php: the label "com.quirecms.server.site"', $text, 'Another site\'s name.');
        self::assertStringContainsString('the label "com.quirecms.server.database-upgrade"', $text);
        self::assertStringNotContainsString('com.quirecms.contract', $text, 'The framework\'s own label of a site: the site\'s.');
        self::assertStringContainsString('services.worker: the label "com.docker.compose.project"', $text, 'As "name=value" too.');
        self::assertStringContainsString('services.worker.build: the label "com.quirecms.server.builder"', $text);
        self::assertStringContainsString('volumes.storage_data: the label "com.quirecms.server.link"', $text);
    }

    public function testATmpfsWithDevicesOrSetUserIdProgramsAndAnnotationsAreRefused(): void
    {
        $config = array_replace_recursive($this->site(), ['services' => ['php' => ['tmpfs' => ['/t:exec,suid,dev,size=100g', '/ok:size=64m'], 'annotations' => ['io.kubernetes.cri-o.Devices' => '/dev/fuse']]]]);
        $text = implode("\n", $this->violations($config));

        self::assertStringContainsString('"tmpfs: /t:exec,suid,dev,size=100g": the "suid" option', $text);
        self::assertStringContainsString('the "dev" option', $text);
        self::assertStringNotContainsString('/ok:size=64m', $text);
        self::assertStringContainsString('"annotations" are passed to the container\'s runtime', $text);
    }

    public function testHarmlessValuesOfForbiddenSettingsPass(): void
    {
        $config = array_replace_recursive($this->site(), ['services' => ['php' => ['privileged' => false, 'gpus' => 'false', 'blkio_config' => ['weight' => 300], 'post_start' => [['command' => ['id'], 'privileged' => false]], 'isolation' => 'default', 'oom_kill_disable' => 'false', 'deploy' => ['resources' => ['limits' => ['cpus' => '1.5', 'memory' => '1073741824', 'pids' => 512]], 'restart_policy' => ['condition' => 'on-failure']], 'cap_add' => ['NET_BIND_SERVICE', 'cap_net_bind_service', 'CHOWN', 'SETUID'], 'scale' => 1, 'devices' => [], 'security_opt' => ['no-new-privileges=true'], 'cap_drop' => ['ALL'], 'oom_score_adj' => 0, 'logging' => ['driver' => 'json-file'], 'x-custom' => 'anything', 'build' => ['tags' => ['quire-sites/jane/php-prod:before-update']]], 'worker' => ['network_mode' => 'service:php']]]);

        self::assertSame([], $this->violations($config));
    }

    public function testEverySpellingOfNoNewPrivilegesPasses(): void
    {
        // "=" is Docker's spelling, ":" the one it still takes (with a warning), and a site's own files may have either
        foreach (['no-new-privileges=true', 'no-new-privileges:true', 'no-new-privileges'] as $option) {
            $config = array_replace_recursive($this->site(), ['services' => ['php' => ['security_opt' => [$option]], 'worker' => ['security_opt' => [$option]]]]);

            self::assertSame([], $this->violations($config), $option);
        }
    }

    public function testASitesOwnNetworksKeepToItsAddresses(): void
    {
        $context = new PolicyContext('jane', $this->site, [], Ipv4Cidr::parse('10.72.0.32/27'));
        $addresses = static fn (array $pool, ?PolicyContext $with = null): array => array_values(array_filter(
            new ComposePolicy()->violations(['name' => 'jane', 'networks' => ['default' => ['name' => 'jane_default', 'ipam' => ['config' => [$pool]]]]], $with ?? $context),
            static fn (string $violation): bool => str_contains($violation, 'ipam.config.'),
        ));

        self::assertSame([], $addresses(['subnet' => '10.72.0.32/27', 'ip_range' => '10.72.0.48/28', 'gateway' => '10.72.0.33', 'aux_addresses' => ['spare' => '10.72.0.62']]), 'Its own, as the server pins them.');
        self::assertSame(['Network "default": "ipam.config.subnet: 10.72.0.64/27" isn\'t in the site\'s addresses (its own are 10.72.0.32/27).'], $addresses(['subnet' => '10.72.0.64/27']), 'The next site\'s.');
        self::assertCount(1, $addresses(['subnet' => '10.0.0.0/8']), 'Around everyone\'s.');
        self::assertCount(1, $addresses(['subnet' => '192.168.1.0/24']), 'A range the host may route (a VPN, the office).');
        self::assertCount(1, $addresses(['subnet' => 'not-an-address']));
        self::assertCount(1, $addresses(['subnet' => '10.72.0.32/27', 'gateway' => '10.72.0.1']), 'Its gateway outside them.');
        self::assertCount(1, $addresses(['subnet' => '10.72.0.32/27', 'aux_addresses' => ['host' => '10.72.0.3']]), 'PostgreSQL\'s address on another network.');
        self::assertCount(1, $addresses(['subnet' => '10.72.0.32/27'], new PolicyContext('jane', $this->site, [])), 'Without addresses of its own, none.');
        self::assertSame([], $addresses([], new PolicyContext('jane', $this->site, [])), 'Docker\'s choice, as before the server planned them.');
    }

    public function testASitesNetworkNamesItsSubnetAsTheGateWantsIt(): void
    {
        $context = new PolicyContext('jane', $this->site, [], Ipv4Cidr::parse('10.72.0.32/27'));
        $unnamed = 'Network "cache": it names no subnet: a site\'s networks get their addresses from its own (10.72.0.32/27), which its "default" network has already.';
        $violations = static fn (array $network, ?PolicyContext $with = null): array => new ComposePolicy()->violations(['name' => 'jane', 'networks' => ['cache' => ['name' => 'jane_cache'] + $network]], $with ?? $context);

        self::assertSame([$unnamed], $violations([]), 'A network of its own beside "default": Docker\'s pools would give it anyone\'s addresses.');
        self::assertSame([$unnamed], $violations(['ipam' => ['config' => [['subnet' => '10.72.0.32/27'], ['gateway' => '10.72.0.33']]]]), 'Each pool names one.');
        self::assertSame([], $violations([], new PolicyContext('jane', $this->site, [])), 'A site without addresses of its own yet: Docker\'s.');
    }

    /**
     * @param array<mixed> $config
     *
     * @return list<string>
     */
    private function violations(array $config): array
    {
        return new ComposePolicy()->violations($config, new PolicyContext('jane', $this->site, [
            'quire-edge' => ['php' => ['jane.example', 'www.jane.example']],
            'quire-data' => ['php' => [], 'worker' => []],
        ], site: 'jane'));
    }

    /**
     * The skeleton's production setup with the server's override, as Compose resolves it.
     *
     * @return array<string, mixed>
     */
    private function site(): array
    {
        $build = ['context' => $this->site, 'dockerfile' => 'Dockerfile', 'target' => 'frankenphp_prod'];
        $networks = ['default' => null, 'quire-data' => null];

        return [
            'name' => 'jane',
            'networks' => [
                'default' => ['name' => 'jane_default', 'ipam' => []],
                'quire-edge' => ['name' => 'quire-edge', 'ipam' => [], 'external' => true],
                'quire-data' => ['name' => 'quire-data', 'ipam' => [], 'external' => true],
            ],
            'services' => [
                'php' => [
                    'build' => $build,
                    'image' => 'quire-sites/jane/php-prod',
                    'command' => null,
                    'entrypoint' => null,
                    'environment' => ['SERVER_NAME' => 'http://jane.example, http://www.jane.example, php:80', 'APP_SECRET' => 'x'],
                    'labels' => ['com.quirecms.site' => 'true', 'com.quirecms.server.site' => 'jane'],
                    'networks' => $networks + ['quire-edge' => ['aliases' => ['jane.example', 'www.jane.example']]],
                    'restart' => 'unless-stopped',
                    'security_opt' => ['no-new-privileges=true'],
                    'cap_drop' => ['ALL'],
                    'mem_limit' => '1073741824',
                    'pids_limit' => 512,
                    'volumes' => [
                        ['type' => 'volume', 'source' => 'caddy_data', 'target' => '/data', 'volume' => []],
                        ['type' => 'volume', 'source' => 'caddy_config', 'target' => '/config', 'volume' => []],
                        ['type' => 'volume', 'source' => 'storage_data', 'target' => '/app/storage', 'volume' => []],
                    ],
                ],
                'worker' => [
                    'build' => $build,
                    'image' => 'quire-sites/jane/php-prod',
                    'command' => ['php', 'bin/console', 'messenger:consume', 'quire'],
                    'depends_on' => ['php' => ['condition' => 'service_healthy', 'required' => true]],
                    'healthcheck' => ['test' => ['CMD', 'php', '-r', 'exit(0);']],
                    'networks' => $networks,
                    'restart' => 'unless-stopped',
                    'security_opt' => ['no-new-privileges=true'],
                    'cap_drop' => ['ALL'],
                    'mem_limit' => '536870912',
                    'pids_limit' => 256,
                    'stop_grace_period' => '30s',
                    'volumes' => [['type' => 'volume', 'source' => 'storage_data', 'target' => '/app/storage', 'volume' => []]],
                ],
            ],
            'volumes' => [
                'caddy_config' => ['name' => 'jane_caddy_config'],
                'caddy_data' => ['name' => 'jane_caddy_data'],
                'storage_data' => ['name' => 'jane_storage_data'],
            ],
        ];
    }
}
