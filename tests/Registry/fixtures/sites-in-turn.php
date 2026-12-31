<?php

declare(strict_types=1);

// Another process, for SiteLockTest: work that goes from site to site, each under its lock for a moment.
// Arguments: the locks' namespace, the milliseconds each site takes, and the sites.

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Quire\Server\Registry\LockBusy;
use Quire\Server\Registry\SiteLock;
use Quire\Server\Site\SiteName;

require __DIR__.'/../../../vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
[, $namespace, $milliseconds] = $arguments;
$lock = new SiteLock(DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('DATABASE_URL'))), $namespace);

foreach (array_slice($arguments, 3) as $site) {
    try {
        $lock->run(new SiteName($site), static function () use ($site, $milliseconds): void {
            echo $site, " started\n";
            usleep((int) $milliseconds * 1000);
        });
    } catch (LockBusy) {
        echo $site, " refused\n";
    }
}
