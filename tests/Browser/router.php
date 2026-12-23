<?php

declare(strict_types=1);

namespace Tests\Browser;

use kissj\Application\ApplicationGetter;
use LeanMapper\Connection;
use LogicException;

require __DIR__ . '/../../vendor/autoload.php';

$requestUri = $_SERVER['REQUEST_URI'] ?? null;
$path = parse_url(is_string($requestUri) ? $requestUri : '/', PHP_URL_PATH);
$file = realpath(__DIR__ . '/../../public' . (is_string($path) ? $path : '/'));
if ($file !== false && is_file($file) && str_ends_with($file, '.php') === false) {
    return false; // the built-in server sends the file itself
}

// the same guard as in AppTestCase: the served app must never reach the database of the developer
$databasePath = $_ENV['DATABASE_PATH'] ?? null;
if (
    ($_ENV['DB_TYPE'] ?? null) !== 'sqlite'
    || is_string($databasePath) === false
    || str_starts_with($databasePath, dirname(__DIR__) . '/temp/run_') === false
    || is_file($databasePath) === false
) {
    throw new LogicException('Browser tests must run on the per-process sqlite database, refusing to boot.');
}

// the application takes its base path from here, the built-in server puts the address of a page in it
$_SERVER['SCRIPT_NAME'] = '/index.php';

$app = (new ApplicationGetter())->getApp(dirname(__DIR__) . '/', 'env.testing', dirname($databasePath));

$connection = $app->getContainer()->get(Connection::class);
if ($connection instanceof Connection === false || $connection->getConfig('driver') !== 'sqlite') {
    throw new LogicException('The served app is not connected to sqlite, refusing to run.');
}

$app->run();
