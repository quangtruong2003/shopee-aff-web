<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;

require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (($argv[2] ?? null) === '--keys') {
    $key = $app['config']->get('app.key');
    if (! is_string($key) || $key === '') {
        throw new RuntimeException('Application encryption key is unavailable.');
    }

    echo json_encode([
        'key' => $key,
        'previous_keys' => $app['config']->get('app.previous_keys', []),
        'cipher' => $app['config']->get('app.cipher'),
    ], JSON_THROW_ON_ERROR), PHP_EOL;

    return;
}

$config = $app['db']->connection()->getConfig();
if (! in_array($config['driver'], ['mysql', 'mariadb'], true)) {
    throw new RuntimeException('Expected a MySQL-compatible database.');
}

$lines = ['[client]'];
foreach (['host' => 'host', 'port' => 'port', 'username' => 'user', 'password' => 'password', 'unix_socket' => 'socket'] as $key => $option) {
    if (! isset($config[$key]) || $config[$key] === '') {
        continue;
    }

    $value = str_replace(['\\', '"', "\n", "\r", "\t"], ['\\\\', '\\"', '\\n', '\\r', '\\t'], (string) $config[$key]);
    $lines[] = $option.'="'.$value.'"';
}

if (file_put_contents($argv[2], implode(PHP_EOL, $lines).PHP_EOL) === false) {
    throw new RuntimeException('Unable to write database client configuration.');
}

echo $config['database'];
