<?php

declare(strict_types=1);

namespace Quire\Server\Tests\Docker;

use PHPUnit\Framework\TestCase;
use Quire\Server\Docker\Builders;
use Quire\Server\Docker\ComposePolicy;
use Quire\Server\Docker\Gate;
use Quire\Server\Docker\PolicyContext;
use Quire\Server\Docker\SiteProject;
use Quire\Server\Network\SiteNetworkRange;
use Quire\Server\Process\ProcessResult;
use Quire\Server\Process\SymfonyProcessRunner;
use Quire\Server\Site\Domain;
use Quire\Server\Site\ServerPaths;
use Quire\Server\Site\Site;
use Quire\Server\Site\SiteName;
use Quire\Server\Tests\GateFixture;
use Quire\Server\Tests\LinkAliases;
use Quire\Server\Tests\LoadedScopeStatus;
use Quire\Server\Tests\ScriptedRunner;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

final class GateTest extends TestCase
{
    private const string SERVER = __DIR__.'/../..';

    private string $root;

    private ScriptedRunner $runner;

    #[\Override]
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-gate-'.bin2hex(random_bytes(6));
        $this->runner = new ScriptedRunner();
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testScopeFilesAreTheAgentsToChangeAndTheGatesGroupsToRead(): void
    {
        // The group a test can give: its own (the server's is Gate::GATE_GROUP)
        $group = (int) getmygid();
        new Filesystem()->dumpFile($this->root.'/gate/scopes/kim.json', "{}\n");
        chmod($this->root.'/gate/scopes', 0o700);
        // jane's socket open, as the gate opens it
        GateFixture::gate($this->runner, $this->root, 'jane');
        $gate = new Gate($this->runner, GateFixture::TRUSTED, $this->root.'/gate/scopes', $this->root.'/gate/sites', $this->root.'/gate/docker', new LoadedScopeStatus(), $group);

        $gate->site($this->project('jane'));

        $file = $this->root.'/gate/scopes/jane.json';
        self::assertSame(0o640, fileperms($file) & 0o777, 'Writable by its owner only (the gate refuses anything else), readable by the gate\'s group.');
        self::assertSame($group, filegroup($file));
        self::assertSame(0o750, fileperms($this->root.'/gate/scopes') & 0o777, 'The folder of a release before (0700) too.');
        self::assertSame($group, filegroup($this->root.'/gate/scopes'));
    }

    public function testASitesScopeIsWhatTheServerAllowsIt(): void
    {
        self::assertSame([
            // Its format, first (a later YorvoGate refuses a scope file without it)
            'version' => 1,
            'owner' => ['label' => 'com.docker.compose.project', 'value' => 'jane'],
            'prefixes' => ['jane-', 'jane_'],
            'images' => ['quire-sites/jane/'],
            'networks' => [
                // Its own link only: Compose's own aliases (the service's name and its
                // container's), and its domains', where the front door finds it
                'quire-link-jane' => ['aliases' => ['edge.jane.example.quire.internal', 'edge.www.jane.example.quire.internal', 'jane-php-1', 'jane-php-oneoff', 'jane-worker-1', 'jane-worker-oneoff', 'php', 'worker']],
            ],
            'builders' => ['quire-buildkit-jane'],
            // Where its networks' addresses must be: its project's /27 (the gate refuses any other)
            'subnets' => ['10.72.0.32/27'],
        ], $this->gate()->scope($this->project('jane')));
    }

    public function testASiteWithItsOwnDatabaseDoesntJoinTheServers(): void
    {
        $scope = $this->gate()->scope($this->project('demo', Site::OWN_DATABASE));

        self::assertSame(['quire-link-demo' => ['aliases' => ['demo-php-1', 'demo-php-oneoff', 'edge.demo.example.quire.internal', 'edge.www.demo.example.quire.internal', 'php']]], $scope['networks'] ?? null, 'Its php for the front door; its worker stays off: it reaches no PostgreSQL there.');
    }

    public function testEachOperationHasTheScopeWrittenAndTheSitesOwnDockerConfiguration(): void
    {
        $gate = $this->gate('jane');
        $env = $gate->site($this->project('jane'));
        $file = $this->root.'/gate/scopes/jane.json';

        self::assertSame(['DOCKER_CONFIG' => $this->root.'/gate/docker/jane', 'DOCKER_HOST' => false, 'DOCKER_CONTEXT' => false, 'BUILDX_BUILDER' => false], $env, 'Nothing else decides where Docker\'s CLI goes.');
        self::assertSame($gate->scope($this->project('jane')), json_decode((string) file_get_contents($file), true));
        self::assertSame('640', \sprintf('%o', fileperms($file) & 0o777), 'Only its owner may change it, or the gate refuses it; the gate\'s group may read it.');
        self::assertSame('700', \sprintf('%o', fileperms($this->root.'/gate/docker/jane') & 0o777));
        self::assertSame('{"currentContext":"quire"}', file_get_contents($this->root.'/gate/docker/jane/config.json'));
        $context = json_decode((string) file_get_contents($this->root.'/gate/docker/jane/contexts/meta/'.hash('sha256', 'quire').'/meta.json'), true);
        self::assertIsArray($context);
        self::assertSame(['docker' => ['Host' => 'unix://'.$this->root.'/gate/sites/jane.sock', 'SkipTLSVerify' => false]], $context['Endpoints'] ?? null, 'Its own socket, for Compose and for its builder.');
        self::assertSame([], $this->runner->runs, 'No program runs for it.');

        $written = filemtime($file);
        clearstatcache();
        touch($file, 1_000_000);
        $gate->site($this->project('jane'));
        clearstatcache();
        self::assertSame(1_000_000, filemtime($file), 'Unchanged: not written again.');
        self::assertNotFalse($written);
    }

    public function testTheGateMustOpenTheSitesSocket(): void
    {
        $gate = new Gate($this->runner, GateFixture::TRUSTED, $this->root.'/gate/scopes', $this->root.'/gate/sites', $this->root.'/gate/docker', new LoadedScopeStatus());
        $this->expectExceptionMessageIsOrContains('The Docker gate didn\'t open the socket of "jane"');

        $gate->site($this->project('jane'));
    }

    public function testTheGateIsAskedAboutTheExactFileWrittenAndWhenItsGone(): void
    {
        GateFixture::open($this->root, 'jane');
        $status = new LoadedScopeStatus();
        $gate = new Gate($this->runner, GateFixture::TRUSTED, $this->root.'/gate/scopes', $this->root.'/gate/sites', $this->root.'/gate/docker', $status);

        $gate->site($this->project('jane'));
        $written = hash_file('sha256', $this->root.'/gate/scopes/jane.json');
        $gate->site($this->project('jane'));
        $gate->remove('jane');

        self::assertSame([['jane', $written], ['jane', $written], ['jane', null]], $status->asked, 'The file as written; asked again unchanged (the gate may have refused it since); then whether it\'s gone.');
    }

    public function testNothingIsDoneForASiteWhoseScopeTheGateRefused(): void
    {
        GateFixture::open($this->root, 'jane');
        $gate = new Gate($this->runner, GateFixture::TRUSTED, $this->root.'/gate/scopes', $this->root.'/gate/sites', $this->root.'/gate/docker', new LoadedScopeStatus(['jane' => ['state' => 'reserved', 'reason' => 'its prefix "jane-" collides with "jane-blog"']]));
        $this->expectExceptionMessageIsOrContains('The Docker gate refused the scope of "jane" (reserved): its prefix "jane-" collides with "jane-blog"');

        $gate->site($this->project('jane'));
    }

    public function testNoScopeActsForTheServersOwnNames(): void
    {
        // Nor a project with "_": Compose's aliases would be names Docker's DNS doesn't take. Nor 12 hex
        // digits: the prefix "<project>_" would be a recreated container's name, which the gate refuses.
        foreach (['quire-server', 'quire', '../jane', 'Jane', '', 'demo_x', 'deadbeefcafe'] as $project) {
            try {
                SiteProject::checked($project);
                self::fail($project.' was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }

        self::assertSame('jane-blog', SiteProject::checked('jane-blog'));
    }

    public function testAtTheStartOnlyTheRegistrysSitesHaveAScope(): void
    {
        $gate = $this->gate('jane', 'jane-blog');
        new Filesystem()->dumpFile($this->root.'/gate/scopes/gone.json', '{}');
        new Filesystem()->mkdir($this->root.'/gate/docker/gone');
        new Filesystem()->mkdir($this->root.'/sites/quire-server');

        $outcome = $gate->reconcile([$this->project('jane'), $this->project('jane-blog'), new SiteProject($this->root.'/sites/quire-server', $this->root.'/sites/quire-server/prod.env', new PolicyContext('quire-server', $this->root.'/sites/quire-server', []))]);

        self::assertSame(['gone'], $outcome['removed']);
        self::assertSame(['quire-server'], array_keys($outcome['failed']), 'Said, and the others go on.');
        self::assertFileExists($this->root.'/gate/scopes/jane.json');
        self::assertFileExists($this->root.'/gate/scopes/jane-blog.json');
        self::assertFileDoesNotExist($this->root.'/gate/scopes/gone.json');
        self::assertFileDoesNotExist($this->root.'/gate/scopes/quire-server.json');
        self::assertDirectoryDoesNotExist($this->root.'/gate/docker/gone');

        $gate->remove('jane');
        self::assertFileDoesNotExist($this->root.'/gate/scopes/jane.json');
        self::assertDirectoryDoesNotExist($this->root.'/gate/docker/jane');
    }

    /**
     * The gate itself (YorvoGate, the image the server runs) reads the server's settings and the scopes
     * the agent writes: sites whose names nest included.
     */
    public function testTheGateAcceptsWhatTheAgentWrites(): void
    {
        $gate = $this->gate('jane', 'jane-blog', 'demo');

        foreach ([$this->project('jane'), $this->project('jane-blog'), $this->project('demo', Site::OWN_DATABASE)] as $project) {
            $gate->site($project);
        }

        $check = $this->check();

        self::assertTrue($check->successful(), $check->output.$check->errorOutput);
        self::assertStringContainsString('sites (scoped, scope_sockets '.$this->root.'/gate/sites): ok, 3 scopes', $check->output);
    }

    /**
     * No site's prefix ("<project>-") covers a name "edge.<domain>.quire.internal": no project's name has a
     * ".". So a domain that starts with another site's name ("jane-blog.example" next to "jane") is no
     * name the gate gives that other site, and every scope is valid.
     */
    public function testNoSitesPrefixCoversAnotherSitesNamesOnItsLink(): void
    {
        $sites = ['edge' => ['edge.example'], 'edge-x' => ['edge-x.com'], 'jane' => ['jane.example'], 'jane-blog' => ['jane-blog.example']];
        $gate = $this->gate(...array_keys($sites));

        foreach ($sites as $name => $domains) {
            $gate->site($this->project($name, domains: $domains));
        }

        $check = $this->check();
        self::assertTrue($check->successful(), $check->output.$check->errorOutput);
        self::assertStringContainsString('ok, 4 scopes', $check->output);

        $aliases = fn (string $name): array => LinkAliases::in(json_decode((string) file_get_contents($this->root.'/gate/scopes/'.$name.'.json'), true), 'quire-link-'.$name);
        foreach ($sites as $name => $domains) {
            self::assertSame(array_map(static fn (string $domain): string => 'edge.'.$domain.'.quire.internal', $domains), array_values(array_filter($aliases($name), static fn (string $alias): bool => str_ends_with($alias, '.quire.internal'))), $name.': its "edge." names only.');
        }
    }

    public function testTheGateHoldsSitesToWhatThePolicyAllows(): void
    {
        $config = Yaml::parseFile(self::SERVER.'/gate/yorvogate.yaml');
        $listeners = \is_array($config) && \is_array($config['listeners'] ?? null) ? $config['listeners'] : [];
        $sites = array_first(array_filter($listeners, static fn (mixed $listener): bool => \is_array($listener) && 'sites' === ($listener['name'] ?? null))) ?? [];
        $containers = \is_array($sites['containers'] ?? null) ? $sites['containers'] : [];

        self::assertSame(ComposePolicy::ALLOWED_CAPABILITIES, $containers['capabilities'] ?? null);
        self::assertTrue($containers['drop_all_capabilities'] ?? null);
        self::assertTrue($containers['no_new_privileges'] ?? null);
        self::assertSame(ComposePolicy::ULIMITS, $containers['ulimits'] ?? null);
        self::assertSame(ComposePolicy::MAX_MEMORY, $containers['max_memory'] ?? null);
        self::assertSame(ComposePolicy::MAX_PIDS, $containers['max_pids'] ?? null);
        self::assertSame([PolicyContext::IMAGES], $containers['protected_images'] ?? null);
        self::assertSame(Builders::APPARMOR, $sites['builder_apparmor_profiles'] ?? null);
        self::assertArrayNotHasKey('allow_privileged_builders', $sites, 'A privileged builder is root on the host for the site.');
        self::assertSame(['trusted', 'sites'], array_map(static fn (mixed $listener): mixed => \is_array($listener) ? $listener['name'] ?? null : null, $listeners));
        self::assertSame('unix:///run/yorvogate/trusted/trusted.sock', \is_array($listeners[0] ?? null) ? $listeners[0]['address'] ?? null : null, 'No TCP: no network reaches the gate.');
    }

    public function testNoSiteIsAskedOfAPersonOrEnds(): void
    {
        foreach ([$this->project('jane'), $this->project('demo', Site::OWN_DATABASE)] as $project) {
            $scope = $this->gate()->scope($project);

            self::assertArrayNotHasKey('expires', $scope, 'A site\'s scope doesn\'t end at a time.');
            self::assertArrayNotHasKey('on_expiry', $scope);
        }

        $config = Yaml::parseFile(self::SERVER.'/gate/yorvogate.yaml');
        self::assertIsArray($config);
        $listeners = \is_array($config['listeners'] ?? null) ? $config['listeners'] : [];
        self::assertNotEmpty($listeners);

        foreach ([$config, ...$listeners] as $part) {
            self::assertIsArray($part);
            self::assertArrayNotHasKey('approvable', $part, 'No request beyond the policy is asked of a person.');
            self::assertArrayNotHasKey('approvals', $part, 'No approvals, and so no webhook.');
            self::assertArrayNotHasKey('expiry_removal', $part, 'The gate removes no site\'s objects.');
        }
    }

    /**
     * The admin listener answers the machine's monitoring: a unix socket only root and the group of
     * server.env's QUIRE_SERVER_GATE_MONITOR_GID reach (the gate's own group, as the listener names
     * none), in a host folder no other service mounts, naming no site.
     */
    public function testTheAdminSocketIsForTheMachinesMonitoringOnly(): void
    {
        $config = Yaml::parseFile(self::SERVER.'/gate/yorvogate.yaml');
        self::assertIsArray($config);
        self::assertSame(['address' => 'unix:///run/yorvogate/admin/admin.sock', 'scope_labels' => false], $config['admin'] ?? null, 'No TCP, the gate\'s own group, and no site named in its answers.');

        $compose = Yaml::parseFile(self::SERVER.'/compose.yaml');
        self::assertIsArray($compose);
        $services = \is_array($compose['services'] ?? null) ? $compose['services'] : [];
        $gate = \is_array($services['gate'] ?? null) ? $services['gate'] : [];
        self::assertSame('0:${QUIRE_SERVER_GATE_MONITOR_GID:-59990}', $gate['user'] ?? null, 'Its group is the one the admin socket is for, 59990 unless set.');
        self::assertSame(['0'], $gate['group_add'] ?? null, 'Root\'s too, which its other listeners name.');
        self::assertContains('/run/quire-gate/admin:/run/yorvogate/admin', \is_array($gate['volumes'] ?? null) ? $gate['volumes'] : [], 'The host folder the monitoring reads.');
        self::assertSame([['name' => 'trusted', 'group' => 0], ['name' => 'sites', 'group' => 0]], array_map(static fn (mixed $listener): array => ['name' => \is_array($listener) ? $listener['name'] ?? null : null, 'group' => \is_array($listener) ? $listener['socket_group'] ?? null : null], \is_array($config['listeners'] ?? null) ? $config['listeners'] : []), 'Every other socket names root\'s group: never the monitoring\'s.');

        foreach ($services as $name => $service) {
            $volumes = \is_array($service) && \is_array($service['volumes'] ?? null) ? $service['volumes'] : [];

            foreach ($volumes as $volume) {
                if ('gate' !== $name && \is_string($volume)) {
                    self::assertStringNotContainsString('quire-gate/admin', $volume, \sprintf('%s doesn\'t reach the admin socket.', $name));
                }
            }
        }
    }

    public function testTheServerRunsTheGateTheTestsCheck(): void
    {
        $compose = Yaml::parseFile(self::SERVER.'/compose.yaml');
        $services = \is_array($compose) && \is_array($compose['services'] ?? null) ? $compose['services'] : [];
        $image = \is_array($services['gate'] ?? null) ? $services['gate']['image'] ?? null : null;
        self::assertIsString($image);
        self::assertMatchesRegularExpression('#^ghcr\.io/yorvolabs/yorvogate:[0-9.]+(?:-rc\.[0-9]+)?@sha256:[0-9a-f]{64}\z#', $image);
        self::assertStringContainsString('FROM '.$image.' AS yorvogate', (string) file_get_contents(self::SERVER.'/Dockerfile'));
    }

    public function testTheDockerProxyOfAnEarlierReleaseGoes(): void
    {
        $this->runner = new ScriptedRunner([
            'docker container ls' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command, "0123456789ab\n"),
            'docker container rm' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
            'docker network inspect' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command, "quire-docker\n"),
            'docker network rm' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command),
        ]);

        self::assertTrue($this->gate()->removeDockerProxy());
        self::assertSame([
            ['docker', 'container', 'ls', '--all', '--quiet', '--filter', 'label=com.docker.compose.project=quire-server', '--filter', 'label=com.docker.compose.service=docker-proxy'],
            ['docker', 'container', 'rm', '--force', '0123456789ab'],
            ['docker', 'network', 'inspect', '--format', '{{.Name}}', 'quire-docker'],
            ['docker', 'network', 'rm', 'quire-docker'],
        ], array_column($this->runner->runs, 'command'));
        self::assertSame(GateFixture::TRUSTED, $this->runner->runs[0]['env']['DOCKER_HOST'] ?? null);

        $this->runner = new ScriptedRunner([
            'docker container ls' => static fn (array $command): ProcessResult => ScriptedRunner::ok($command, ''),
            'docker network inspect' => static fn (array $command): ProcessResult => ScriptedRunner::failed($command, 'Error: No such network: quire-docker'),
        ]);
        self::assertFalse($this->gate()->removeDockerProxy(), 'Once gone, nothing to do.');
    }

    private function gate(string ...$open): Gate
    {
        return GateFixture::gate($this->runner, $this->root, ...$open);
    }

    /**
     * @param list<string>|null $domains Its domains, "<name>.example" and "www.<name>.example" if null
     */
    private function project(string $name, string $database = Site::SHARED_DATABASE, ?array $domains = null): SiteProject
    {
        $site = new SiteName($name);
        $paths = new ServerPaths($this->root);
        new Filesystem()->mkdir($paths->site($site));
        $domains ??= [$site->value.'.example', 'www.'.$site->value.'.example'];

        return SiteProject::of($paths, $site, array_map(static fn (string $domain): Domain => new Domain($domain), $domains), $name, $database, new SiteNetworkRange(SiteNetworkRange::DEFAULT)->block(0));
    }

    /**
     * Runs the gate's own check (YorvoGate, the image the server runs) on the server's settings and the
     * scope files in the test's folder.
     */
    private function check(): ProcessResult
    {
        $config = str_replace(['/etc/yorvogate/sites', '/run/yorvogate/sites', '/run/yorvogate/trusted', '/run/yorvogate/admin', '/var/lib/quire-gate/'], [$this->root.'/gate/scopes', $this->root.'/gate/sites', $this->root.'/gate/trusted', $this->root.'/gate/admin', $this->root.'/gate/state/'], (string) file_get_contents(self::SERVER.'/gate/yorvogate.yaml'));
        new Filesystem()->dumpFile($this->root.'/yorvogate.yaml', $config);
        new Filesystem()->mkdir($this->root.'/gate/state', 0o700);

        return new SymfonyProcessRunner()->run(['yorvogate', 'check', '--config', $this->root.'/yorvogate.yaml'], timeout: 60);
    }
}
