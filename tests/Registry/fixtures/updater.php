<?php

declare(strict_types=1);

// Another process, for SiteLockTest: an update of the server, which waits for its lock and then holds it
// until it's stopped. Argument: the locks' namespace.

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Quire\Server\Registry\SiteLock;

require __DIR__.'/../../../vendor/autoload.php';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
$lock = new SiteLock(DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('DATABASE_URL'))), $arguments[1]);
echo $lock->lockServer() ? "updating\n" : "refused\n";
sleep(60);
